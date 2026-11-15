<?php

namespace App\Console\Commands;

use App\Jobs\EvaluateChallengesJob;
use App\Jobs\ProcessMatchNotification;
use App\Models\DotaMatch;
use App\Models\Member;
use App\Services\DailyChallenge\ChallengeDayReviewState;
use App\Services\MatchIngestion\IngestResult;
use App\Services\MatchIngestion\MatchIngestService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * Backfill: re-insert matches missed during an outage.
 *
 * Discovery pages Steam GetMatchHistory per Player back to the lower bound; Match details
 * come from OpenDota through the same path as matches:check (attempts ladder + breaker).
 * Matches that ended within the last 24 h get a Late notification; older ones are
 * inserted silently. Challenges are scored only for days not yet reviewed.
 */
class BackfillMatchesCommand extends Command
{
    protected $signature = 'matches:backfill
                            {--since= : Lower bound (unix timestamp or date). Defaults to the newest stored match_timestamp}
                            {--dry-run : List the matches that would be backfilled without fetching details or writing anything}';

    protected $description = 'Backfill matches missed during an outage (Late notifications for the last 24 h only)';

    public function handle(MatchIngestService $ingest, ChallengeDayReviewState $reviewState): int
    {
        $since = $this->resolveSince();

        if ($since === null) {
            $this->error('No lower bound: pass --since or store at least one match first.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $lock = null;

        try {
            $lock = Cache::lock(MatchIngestService::LOCK, 1800);

            if (! $lock->get()) {
                $this->warn('Another match ingestion (check or backfill) is running. Try again later.');

                return self::FAILURE;
            }
        } catch (\Throwable) {
            $lock = null;
        }

        try {
            return $this->backfill($ingest, $reviewState, $since, $dryRun);
        } finally {
            try {
                $lock?->release();
            } catch (\Throwable) {
                // Expires on its own.
            }
        }
    }

    protected function backfill(MatchIngestService $ingest, ChallengeDayReviewState $reviewState, Carbon $since, bool $dryRun): int
    {
        $members = Member::get();

        if ($members->isEmpty()) {
            $this->warn('No members found');

            return self::SUCCESS;
        }

        $this->info("Backfilling matches since {$since->toDateTimeString()}".($dryRun ? ' (dry run)' : ''));

        $candidates = $ingest->discoverSince($members, $since, fn (string $message) => $this->warn($message));

        if ($candidates === []) {
            $this->info('No missed matches found');

            return self::SUCCESS;
        }

        $notifyWithin = now()->subHours((int) config('dota.backfill.notify_within_hours', 24));

        if ($dryRun) {
            $rows = array_map(function (array $candidate) use ($notifyWithin) {
                $startedAt = isset($candidate['start_time']) ? Carbon::createFromTimestamp($candidate['start_time'])->setTimezone(config('app.timezone')) : null;

                return [
                    $candidate['match_id'],
                    $startedAt?->toDateTimeString() ?? '-',
                    $startedAt && $startedAt->gte($notifyWithin) ? 'late notification (if ended < 24 h ago)' : 'silent',
                ];
            }, array_values($candidates));

            $this->table(['Match ID', 'Started at', 'Expected handling'], $rows);
            $this->info(count($candidates).' match(es) would be backfilled. Nothing was written.');

            return self::SUCCESS;
        }

        $counts = ['inserted' => 0, 'late' => 0, 'silent' => 0, 'challenges' => 0, 'pending' => 0];

        foreach ($candidates as $matchId => $candidate) {
            $result = $ingest->ingest($candidate, $members, 'backfill');

            if ($result->status === IngestResult::STOPPED) {
                $this->warn('OpenDota unavailable (quota or circuit open). Stopping; run again later.');

                break;
            }

            if ($result->status !== IngestResult::INSERTED) {
                $counts['pending']++;
                $this->line("Match {$matchId}: {$result->status}");

                continue;
            }

            $counts['inserted']++;
            $dotaMatch = $result->match;
            $finishedAt = $dotaMatch->finished_at ?? $dotaMatch->match_timestamp;

            if ($finishedAt !== null && $finishedAt->gte($notifyWithin)) {
                $ingest->dispatchSafely('ProcessMatchNotification', $matchId, fn () => ProcessMatchNotification::dispatch($dotaMatch, true));
                $counts['late']++;
                $this->line("Match {$matchId}: stored, late notification sent");
            } else {
                // Too old to notify: no message and no Parse / AI analysis for it either.
                if ($dotaMatch->parse_status === 'pending') {
                    $dotaMatch->update(['parse_status' => 'skipped']);
                }

                $counts['silent']++;
                $this->line("Match {$matchId}: stored silently");
            }

            if ($finishedAt !== null && ! $reviewState->isReviewed($finishedAt)) {
                $ingest->dispatchSafely('EvaluateChallengesJob', $matchId, fn () => EvaluateChallengesJob::dispatch($dotaMatch));
                $counts['challenges']++;
            }
        }

        $this->info("Inserted {$counts['inserted']} (late: {$counts['late']}, silent: {$counts['silent']}), challenges evaluated: {$counts['challenges']}, not available yet: {$counts['pending']}");

        return self::SUCCESS;
    }

    protected function resolveSince(): ?Carbon
    {
        $since = $this->option('since');

        if ($since !== null && $since !== '') {
            return is_numeric($since)
                ? Carbon::createFromTimestamp((int) $since)->setTimezone(config('app.timezone'))
                : Date::parse($since);
        }

        $max = DotaMatch::max('match_timestamp');

        return $max ? Date::parse($max) : null;
    }
}
