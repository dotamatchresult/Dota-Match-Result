<?php

namespace App\Services\OpenDota;

use App\Models\ProviderCircuit;
use App\Support\SafeLog;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The only way the app talks to OpenDota.
 *
 * Every response refreshes the quota counters from the X-Rate-Limit-Remaining-*
 * headers and feeds a circuit breaker persisted in provider_circuits:
 *  - 429, or remaining-day <= 0: open until the next daily reset
 *    (a 429 saying "minute rate limit", or whose headers still show daily quota left,
 *    is a per-minute limit: open 60 s)
 *  - remaining-minute <= 0: open 60 s
 *  - 3 consecutive 5xx / timeouts: open 5 min
 * While the circuit is open no request is sent at all.
 */
class OpenDotaClient
{
    public const PROVIDER = 'opendota';

    public function matchDetails(string $matchId): OpenDotaResult
    {
        return $this->get("/api/matches/{$matchId}");
    }

    public function get(string $path, array $query = []): OpenDotaResult
    {
        return $this->send('get', $path, $query);
    }

    public function post(string $path): OpenDotaResult
    {
        return $this->send('post', $path);
    }

    /**
     * Whether a request may be sent right now (circuit closed or its open period elapsed).
     */
    public function isAvailable(): bool
    {
        $circuit = $this->circuit();

        return $circuit === null || ! $circuit->isOpen();
    }

    /**
     * Last known daily quota left, or null when unknown or observed before the last daily reset.
     */
    public function remainingDay(): ?int
    {
        $circuit = $this->circuit();

        if ($circuit === null || $circuit->remaining_day === null || $circuit->quota_observed_at === null) {
            return null;
        }

        if ($circuit->quota_observed_at->lt($this->currentQuotaDayStart())) {
            return null;
        }

        return $circuit->remaining_day;
    }

    /**
     * New Parse requests cost ~10 calls, so they only go out while plenty of daily
     * quota is left. Match details always have priority.
     */
    public function canRequestParse(): bool
    {
        if (! $this->isAvailable()) {
            return false;
        }

        $remaining = $this->remainingDay();

        return $remaining === null || $remaining >= (int) config('dota.opendota.parse_min_remaining_day', 500);
    }

    public function circuit(): ?ProviderCircuit
    {
        try {
            return ProviderCircuit::where('provider', self::PROVIDER)->first();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function send(string $method, string $path, array $query = []): OpenDotaResult
    {
        if (! $this->isAvailable()) {
            return new OpenDotaResult(OpenDotaResult::BLOCKED, error: 'circuit open');
        }

        $url = rtrim((string) config('services.opendota.base_url', 'https://api.opendota.com'), '/').'/'.ltrim($path, '/');
        $timeout = (int) config('services.opendota.timeout', 30);

        $response = null;
        $exception = null;

        try {
            $request = Http::timeout($timeout)->acceptJson();
            $response = $method === 'post' ? $request->post($url) : $request->get($url, $query);
        } catch (\Throwable $e) {
            $exception = $e;
        }

        if ($exception !== null || ! $response instanceof Response) {
            $error = SafeLog::sanitize($exception?->getMessage() ?? 'no response');
            $this->recordOutcome(null, null, null);
            SafeLog::warning('OpenDota request failed', ['path' => $path, 'error' => $error]);

            return new OpenDotaResult(OpenDotaResult::SERVER_ERROR, error: $error);
        }

        $status = $response->status();
        $this->recordOutcome(
            $status,
            $this->headerInt($response, 'X-Rate-Limit-Remaining-Day'),
            $this->headerInt($response, 'X-Rate-Limit-Remaining-Minute'),
            $status === 429 ? $response->body() : null,
        );

        $data = null;

        try {
            $data = $response->json();
        } catch (\Throwable) {
            $data = null;
        }

        $outcome = match (true) {
            $response->successful() => OpenDotaResult::OK,
            $status === 404 => OpenDotaResult::NOT_FOUND,
            $status === 429 => OpenDotaResult::RATE_LIMITED,
            $status >= 500 => OpenDotaResult::SERVER_ERROR,
            default => OpenDotaResult::CLIENT_ERROR,
        };

        $error = $outcome === OpenDotaResult::OK ? null : SafeLog::sanitize($response->body(), 300);

        if ($outcome !== OpenDotaResult::OK && $outcome !== OpenDotaResult::NOT_FOUND) {
            SafeLog::warning('OpenDota request unsuccessful', ['path' => $path, 'status' => $status, 'error' => $error]);
        }

        return new OpenDotaResult($outcome, $status, $data, $error);
    }

    /**
     * Update quota counters and breaker state. A null status means timeout / connection error.
     * $body is only passed for 429s, to tell a per-minute limit from the daily one.
     */
    protected function recordOutcome(?int $status, ?int $remainingDay, ?int $remainingMinute, ?string $body = null): void
    {
        $failed = false;

        try {
            $circuit = ProviderCircuit::firstOrNew(['provider' => self::PROVIDER]);
            $circuit->consecutive_failures ??= 0;
            $circuit->state ??= ProviderCircuit::STATE_CLOSED;

            if ($remainingDay !== null) {
                $circuit->remaining_day = $remainingDay;
                $circuit->quota_observed_at = now();
            }

            if ($remainingMinute !== null) {
                $circuit->remaining_minute = $remainingMinute;
            }

            $circuit->last_status = $status;

            if ($status === null || $status >= 500) {
                $circuit->consecutive_failures++;

                if ($circuit->consecutive_failures >= (int) config('dota.opendota.failure_threshold', 3)) {
                    $this->open($circuit, now()->addMinutes((int) config('dota.opendota.failure_open_minutes', 5)), 'failures');
                }
            } else {
                $circuit->consecutive_failures = 0;

                if ($status === 429) {
                    // "minute rate limit exceeded" vs "daily api limit exceeded"; the body wins
                    // because a 429 may come without quota headers.
                    $minuteLimit = $body !== null && stripos($body, 'minute') !== false;
                    $dailyLimit = $body !== null && stripos($body, 'daily') !== false;

                    if ($minuteLimit || (! $dailyLimit && $remainingDay !== null && $remainingDay > 0)) {
                        $this->open($circuit, now()->addSeconds((int) config('dota.opendota.minute_open_seconds', 60)), 'minute_limit');
                    } else {
                        $this->open($circuit, $this->nextDailyReset(), 'daily_limit');
                    }
                } elseif ($remainingDay !== null && $remainingDay <= 0) {
                    $this->open($circuit, $this->nextDailyReset(), 'daily_limit');
                } elseif ($remainingMinute !== null && $remainingMinute <= 0) {
                    $this->open($circuit, now()->addSeconds((int) config('dota.opendota.minute_open_seconds', 60)), 'minute_limit');
                } else {
                    $circuit->state = ProviderCircuit::STATE_CLOSED;
                    $circuit->open_until = null;
                    $circuit->open_reason = null;
                }
            }

            $circuit->save();
        } catch (\Throwable) {
            $failed = true;
        }

        if ($failed) {
            SafeLog::error('Failed to persist OpenDota circuit state', ['status' => $status]);
        }
    }

    protected function open(ProviderCircuit $circuit, CarbonInterface $until, string $reason): void
    {
        $circuit->state = ProviderCircuit::STATE_OPEN;
        $circuit->open_until = Carbon::instance($until)->setTimezone(config('app.timezone'));
        $circuit->open_reason = $reason;
    }

    protected function nextDailyReset(): Carbon
    {
        return $this->currentQuotaDayStart()->addDay();
    }

    /**
     * Start of the current OpenDota quota day (midnight in the configured reset timezone),
     * expressed in the app timezone.
     */
    protected function currentQuotaDayStart(): Carbon
    {
        $timezone = (string) config('dota.opendota.daily_reset_timezone', 'UTC');

        return now()->setTimezone($timezone)->startOfDay()->setTimezone(config('app.timezone'));
    }

    protected function headerInt(Response $response, string $name): ?int
    {
        $value = $response->header($name);

        return is_numeric($value) ? (int) $value : null;
    }
}
