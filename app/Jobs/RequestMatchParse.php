<?php

namespace App\Jobs;

use App\Models\DotaMatch;
use App\Services\OpenDota\OpenDotaClient;
use App\Services\OpenDotaParseService;
use App\Support\SafeLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RequestMatchParse implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public DotaMatch $dotaMatch
    ) {
        // Delay by 60 seconds to ensure OpenDota has received match data
        $this->delay(now()->addSeconds(60));
    }

    /**
     * Execute the job.
     */
    public function handle(OpenDotaParseService $parseService, ?OpenDotaClient $client = null): void
    {
        $client ??= app(OpenDotaClient::class);

        // Match details have priority over Parse: while the quota is low or the
        // breaker is open, defer the Parse (still retriable, not counted, not failed).
        if (! $client->canRequestParse()) {
            $this->defer();

            return;
        }

        // Request parse from OpenDota
        $result = $parseService->requestParse($this->dotaMatch->match_id);

        if (! $result) {
            // The call itself may have hit the quota (429 / remaining-day 0): defer, don't fail.
            if (! $client->canRequestParse()) {
                $this->defer();

                return;
            }

            SafeLog::warning('Failed to request parse for match', [
                'match_id' => $this->dotaMatch->match_id,
            ]);

            $this->dotaMatch->update([
                'parse_status' => 'failed',
            ]);

            return;
        }

        // Update match with parse job information
        $this->dotaMatch->update([
            'parse_status' => 'parsing',
            'parse_job_id' => $result['job']['jobId'] ?? null,
            'parse_requested_at' => now(),
        ]);

        SafeLog::info('Parse requested for match', [
            'match_id' => $this->dotaMatch->match_id,
            'job_id' => $this->dotaMatch->parse_job_id,
        ]);
    }

    /**
     * Leave the Parse for a later matches:request-parses run.
     *
     * 'deferred' does not block ChallengeReviewGuardService (only 'pending' does) and is
     * picked up again by RequestMatchParsesCommand once quota is available.
     */
    private function defer(): void
    {
        $this->dotaMatch->update([
            'parse_status' => 'deferred',
        ]);

        SafeLog::info('Parse request deferred (OpenDota quota low or circuit open)', [
            'match_id' => $this->dotaMatch->match_id,
        ]);
    }

    /**
     * Get the number of times the job should be attempted.
     */
    public function tries(): int
    {
        return 3;
    }

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [30, 120, 300]; // 30s, 2min, 5min
    }
}
