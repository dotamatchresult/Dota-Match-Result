<?php

namespace App\Console\Commands;

use App\Jobs\EvaluateChallengesJob;
use App\Jobs\ProcessMatchNotification;
use App\Models\DotaMatch;
use App\Models\Member;
use App\Services\DailyChallenge\ChallengeDayReviewState;
use App\Services\MatchIngestion\IngestResult;
use App\Services\MatchIngestion\MatchIngestService;
use App\Services\OpenDota\OpenDotaClient;
use App\Support\SafeLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class CheckMatchesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'matches:check {match_id? : Optional specific match ID to process} {--force : Delete existing match data before processing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check for new DotA 2 matches for all registered members, or process a specific match';

    /**
     * Execute the console command.
     *
     * Discovery via Steam GetMatchHistory (once per Player), Match details via OpenDota
     * only, with per-match retry memory (match_fetch_attempts) and the OpenDota breaker.
     */
    public function handle(MatchIngestService $ingest, OpenDotaClient $openDota): int
    {
        // Check and display last execution time
        $this->writeLog();

        $force = $this->option('force');

        // If match_id argument is provided, process that specific match
        $matchId = $this->argument('match_id');
        if ($matchId) {
            return $this->processSingleMatch($ingest, $openDota, (string) $matchId, (bool) $force);
        }

        // If force option is set, remind user to provide match_id for specific processing
        if ($force) {
            $this->warn('The --force option only available when a match_id is provided.');

            return self::FAILURE;
        }

        $lock = $this->acquireLock();

        if ($lock === false) {
            $this->warn('Another match ingestion (check or backfill) is running. Skipping.');

            return self::SUCCESS;
        }

        try {
            return $this->checkNewMatches($ingest);
        } finally {
            $this->releaseLock($lock);
        }
    }

    protected function checkNewMatches(MatchIngestService $ingest): int
    {
        $this->info('Checking for new matches...');

        /** @var \Illuminate\Database\Eloquent\Collection<int, Member> */
        $members = Member::get();

        if ($members->isEmpty()) {
            $this->warn('No members found to check');

            return self::SUCCESS;
        }

        $matchToCheck = (int) config('dota.match_to_check', 10);

        $candidates = $ingest->discover($members, $matchToCheck, fn (string $message) => $this->warn($message));

        $processedCount = 0;
        $reviewState = app(ChallengeDayReviewState::class);

        // A match stored long after it ended (OpenDota Ingest lag or outage) gets a Late
        // notification; one that ended more than notify_within_hours ago gets none.
        $lateAfter = now()->subMinutes((int) config('dota.late_notification.after_minutes', 60));
        $notifyWithin = now()->subHours((int) config('dota.backfill.notify_within_hours', 24));

        foreach ($candidates as $matchId => $candidate) {
            $result = $ingest->ingest($candidate, $members, 'opendota');

            if ($result->status === IngestResult::STOPPED) {
                $this->warn('OpenDota unavailable (quota or circuit open). Stopping this run.');

                break;
            }

            if ($result->status === IngestResult::WAITING || $result->status === IngestResult::GAVE_UP) {
                continue;
            }

            if ($result->status !== IngestResult::INSERTED) {
                $this->line("Match {$matchId}: details not available yet ({$result->status})");

                continue;
            }

            $dotaMatch = $result->match;
            $finishedAt = $dotaMatch->finished_at ?? $dotaMatch->match_timestamp;
            $isLate = $finishedAt !== null && $finishedAt->lt($lateAfter);

            if ($isLate && $finishedAt->lt($notifyWithin)) {
                // Too old to notify (e.g. after a long OpenDota outage): store silently,
                // with no Parse / AI analysis, same as matches:backfill.
                if ($dotaMatch->parse_status === 'pending') {
                    $dotaMatch->update(['parse_status' => 'skipped']);
                }

                $this->line("Match {$matchId} stored silently (ended more than 24 h ago)");
            } else {
                $this->line($isLate ? "Match {$matchId} stored, late notification" : "Match {$matchId} stored");
                $ingest->dispatchSafely('ProcessMatchNotification', $matchId, fn () => ProcessMatchNotification::dispatch($dotaMatch, $isLate));
                $processedCount++;
            }

            // Late matches only count toward challenges of days not yet reviewed.
            if (! $isLate || ! $reviewState->isReviewed($finishedAt)) {
                $ingest->dispatchSafely('EvaluateChallengesJob', $matchId, fn () => EvaluateChallengesJob::dispatch($dotaMatch));
            }
        }

        if ($processedCount > 0) {
            $this->info("Dispatched {$processedCount} new match notifications");
        } else {
            $this->info('No new matches found');
        }

        return self::SUCCESS;
    }

    /**
     * Process a single specific match by match ID (manual run; bypasses the retry ladder
     * but still respects the OpenDota breaker).
     */
    protected function processSingleMatch(MatchIngestService $ingest, OpenDotaClient $openDota, string $matchId, bool $force = false): int
    {
        $this->info("Processing specific match: {$matchId}");

        // Check if match already exists
        if (DotaMatch::where('match_id', $matchId)->exists()) {
            if (! $force) {
                $this->warn("Match {$matchId} already exists in database. Skipping.");
                $this->warn('Use --force option to repeat the process.');

                return self::SUCCESS;
            }

            DotaMatch::where('match_id', $matchId)->delete();
            $this->warn("Force mode: deleted existing record for match {$matchId}.");
        }

        // Fetch detailed match information
        $details = $openDota->matchDetails($matchId);

        if (! $details->ok() || ! is_array($details->data)) {
            $reason = $details->isUnavailable() ? 'OpenDota quota exhausted or circuit open' : "status {$details->status}";
            $this->error("Failed to fetch details for match {$matchId} ({$reason}). Please check the match ID and try again.");

            return self::FAILURE;
        }

        // Get all members to check who participated
        $members = Member::get();

        if ($members->isEmpty()) {
            $this->warn('No members found in database');

            return self::SUCCESS;
        }

        // Build match data and find participating members
        [, $matchMembers] = $ingest->buildRelevantMatchData($details->data, $members);

        if ($matchMembers->isEmpty()) {
            $this->info("No tracked members found in match {$matchId}. Skipping.");

            return self::SUCCESS;
        }

        $result = $ingest->store($matchId, $details->data, $members, 'opendota');

        if ($result->status !== IngestResult::INSERTED) {
            $this->warn("Match {$matchId} was stored by another process. Skipping.");

            return self::SUCCESS;
        }

        $dotaMatch = $result->match;

        $ingest->dispatchSafely('ProcessMatchNotification', $matchId, fn () => ProcessMatchNotification::dispatch($dotaMatch));
        $ingest->dispatchSafely('EvaluateChallengesJob', $matchId, fn () => EvaluateChallengesJob::dispatch($dotaMatch));

        $memberNames = $matchMembers->pluck('name')->join(', ');
        $this->info("Match {$matchId} processed successfully!");
        $this->info("Outcome: {$result->outcome}");
        $this->info("Members: {$memberNames}");
        $this->info('Notification job dispatched');

        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Contracts\Cache\Lock|false|null Lock, false when held elsewhere, null when locking is unavailable
     */
    protected function acquireLock(): mixed
    {
        $lock = null;

        try {
            $lock = Cache::lock(MatchIngestService::LOCK, 300);

            if (! $lock->get()) {
                return false;
            }
        } catch (\Throwable) {
            // Lock store unavailable: carry on, the scheduler's withoutOverlapping and the
            // unique match_id still prevent duplicate rows and notifications.
            return null;
        }

        return $lock;
    }

    protected function releaseLock(mixed $lock): void
    {
        try {
            $lock?->release();
        } catch (\Throwable) {
            // Expires on its own.
        }
    }

    protected function writeLog(): void
    {
        $logPath = 'matches-check.log';
        $lastExecution = null;
        $failed = false;

        try {
            if (Storage::disk('local')->exists($logPath)) {
                $lastExecution = Storage::disk('local')->get($logPath);
            }

            // Write current execution time
            Storage::disk('local')->put($logPath, now()->format('Y-m-d H:i:s'));
        } catch (\Throwable) {
            $failed = true;
        }

        $this->info($lastExecution ? "Last execution: {$lastExecution}" : 'First time execution');

        if ($failed) {
            SafeLog::warning('matches:check could not read/write its execution log');
        }
    }
}
