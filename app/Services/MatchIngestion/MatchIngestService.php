<?php

namespace App\Services\MatchIngestion;

use App\Enums\GameMode;
use App\Models\DotaMatch;
use App\Models\MatchFetchAttempt;
use App\Models\Member;
use App\Models\Setting;
use App\Services\OpenDota\OpenDotaClient;
use App\Services\OpenDota\OpenDotaResult;
use App\Services\SteamApiService;
use App\Support\SafeLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Discovery (Steam GetMatchHistory, once per Player) and Match details ingestion
 * (OpenDota only) shared by matches:check and matches:backfill.
 *
 * Failed Match details fetches are remembered in match_fetch_attempts so a match
 * that OpenDota has not ingested yet (Ingest lag) is retried on a ladder instead of
 * every minute.
 */
class MatchIngestService
{
    /** Cache lock shared by matches:check and matches:backfill. */
    public const LOCK = 'matches-ingest';

    public function __construct(
        protected SteamApiService $steamApi,
        protected OpenDotaClient $openDota,
    ) {}

    /**
     * Discovery for the newest matches: one GetMatchHistory call per distinct steam_id
     * (several Members can share a Player), merged across Players.
     *
     * @param  Collection<int, Member>  $members
     * @param  (callable(string): void)|null  $warn
     * @return array<string, array{match_id: string, match_seq_num: ?int, start_time: ?int}>
     */
    public function discover(Collection $members, int $limit, ?callable $warn = null): array
    {
        $minimumMatchDate = $this->minimumMatchDate();
        $sleep = (int) config('dota.discovery_sleep_seconds', 1);
        $candidates = [];
        $first = true;

        foreach ($members->groupBy('steam_id') as $steamId => $playerMembers) {
            if (! $first && $sleep > 0) {
                sleep($sleep); // To avoid hitting Steam rate limits
            }
            $first = false;

            $matches = $this->steamApi->getMatchHistory((string) $steamId, $limit);

            if (! is_array($matches)) {
                if ($warn) {
                    $warn("Failed to fetch matches for {$playerMembers->pluck('name')->join(', ')} ({$steamId})");
                }

                continue;
            }

            $this->collectCandidates($matches, $playerMembers, $minimumMatchDate, $candidates);
        }

        return $this->withoutStored($candidates);
    }

    /**
     * Discovery for a Backfill: pages GetMatchHistory backwards (start_at_match_id)
     * per distinct steam_id until matches start before $since.
     *
     * @param  Collection<int, Member>  $members
     * @param  (callable(string): void)|null  $warn
     * @return array<string, array{match_id: string, match_seq_num: ?int, start_time: ?int}>
     */
    public function discoverSince(Collection $members, Carbon $since, ?callable $warn = null): array
    {
        $minimumMatchDate = $this->minimumMatchDate();
        $sleep = (int) config('dota.discovery_sleep_seconds', 1);
        $pageSize = (int) config('dota.backfill.page_size', 100);
        $maxPages = (int) config('dota.backfill.max_pages', 20);
        $candidates = [];
        $first = true;

        foreach ($members->groupBy('steam_id') as $steamId => $playerMembers) {
            $startAt = null;

            for ($page = 0; $page < $maxPages; $page++) {
                if (! $first && $sleep > 0) {
                    sleep($sleep);
                }
                $first = false;

                $matches = $this->steamApi->getMatchHistory((string) $steamId, $pageSize, $startAt);

                if (! is_array($matches)) {
                    if ($warn) {
                        $warn("Failed to fetch match history page for {$steamId}");
                    }

                    break;
                }

                if ($matches === []) {
                    break;
                }

                $inRange = array_filter($matches, fn ($m) => ! isset($m['start_time']) || (int) $m['start_time'] >= $since->getTimestamp());
                $this->collectCandidates($inRange, $playerMembers, $minimumMatchDate, $candidates);

                $reachedBound = count($inRange) < count($matches);
                $lowestId = min(array_map(fn ($m) => (int) $m['match_id'], $matches));

                if ($reachedBound || count($matches) < $pageSize || $lowestId <= 1) {
                    break;
                }

                $startAt = (string) ($lowestId - 1);
            }
        }

        return $this->withoutStored($candidates);
    }

    /**
     * Fetch Match details for one candidate from OpenDota and store it.
     *
     * Respects match_fetch_attempts (no request before next_attempt_at, none after gave_up)
     * and the OpenDota breaker. A STOPPED result means OpenDota is unavailable: callers
     * should stop processing further candidates this run.
     *
     * @param  array{match_id: string, match_seq_num?: ?int, start_time?: ?int, end_time?: ?int}  $candidate
     * @param  Collection<int, Member>  $members
     */
    public function ingest(array $candidate, Collection $members, string $dataSource = 'opendota'): IngestResult
    {
        $matchId = (string) $candidate['match_id'];
        $attempt = $this->findAttempt($matchId);

        if ($attempt !== null && $attempt->state === MatchFetchAttempt::STATE_GAVE_UP) {
            return new IngestResult(IngestResult::GAVE_UP);
        }

        if ($attempt !== null && ! $attempt->isDue()) {
            return new IngestResult(IngestResult::WAITING);
        }

        // First request no earlier than ~3 min after a known match end.
        if ($attempt === null && isset($candidate['end_time'])) {
            $firstAttemptAt = Carbon::createFromTimestamp((int) $candidate['end_time'])
                ->addMinutes((int) config('dota.opendota.first_attempt_delay_minutes', 3));

            if ($firstAttemptAt->isFuture()) {
                $this->saveAttempt(new MatchFetchAttempt([
                    'match_id' => $matchId,
                    'match_seq_num' => $candidate['match_seq_num'] ?? null,
                    'attempts' => 0,
                    'state' => MatchFetchAttempt::STATE_PENDING,
                    'next_attempt_at' => $firstAttemptAt->setTimezone(config('app.timezone')),
                ]));

                return new IngestResult(IngestResult::WAITING);
            }
        }

        if (! $this->openDota->isAvailable()) {
            return new IngestResult(IngestResult::STOPPED);
        }

        $result = $this->openDota->matchDetails($matchId);

        if ($result->isUnavailable()) {
            // 429: the breaker is open now. Not counted against this match.
            return new IngestResult(IngestResult::STOPPED);
        }

        if ($result->ok() && is_array($result->data) && isset($result->data['players'])) {
            return $this->store($matchId, $result->data, $members, $dataSource);
        }

        return $this->recordFailure($matchId, $attempt, $candidate, $result);
    }

    /**
     * Insert the match row. Only the insert that wins gets a DotaMatch back; a losing
     * concurrent insert (unique match_id) returns DUPLICATE and must not notify.
     *
     * @param  Collection<int, Member>  $members
     */
    public function store(string $matchId, array $matchDetails, Collection $members, string $dataSource = 'opendota'): IngestResult
    {
        [$relevantData, $matchMembers] = $this->buildRelevantMatchData($matchDetails, $members);

        $matchMemberIds = $matchMembers->pluck('id')->values()->toArray();
        $outcome = DotaMatch::matchOutcome($relevantData, $matchMemberIds);

        $dotaMatch = null;
        $duplicate = false;

        try {
            $dotaMatch = DotaMatch::create([
                'match_id' => $matchId,
                'match_timestamp' => isset($matchDetails['start_time']) ? now()->setTimestamp($matchDetails['start_time']) : null,
                'finished_at' => $this->calculateFinishedAt($matchDetails),
                'match_data' => $relevantData,
                'members' => $matchMemberIds,
                'data_source' => $dataSource,
                // Only lost general matches are parsed for AI analysis.
                'parse_status' => $outcome === 'Lost' && GameMode::isGeneral($relevantData['game_mode'], $relevantData['lobby_type']) ? 'pending' : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            $duplicate = true;
        }

        $this->deleteAttempt($matchId);

        if ($duplicate || $dotaMatch === null) {
            return new IngestResult(IngestResult::DUPLICATE);
        }

        return new IngestResult(IngestResult::INSERTED, $dotaMatch, $matchMembers, $outcome);
    }

    /**
     * Run a job dispatch so that its failure (sync queue runs it inline) can't stop the caller.
     */
    public function dispatchSafely(string $job, string $matchId, callable $dispatch): bool
    {
        $error = null;

        try {
            $dispatch();
        } catch (\Throwable $e) {
            $error = SafeLog::sanitize($e->getMessage());
        }

        if ($error !== null) {
            SafeLog::error("{$job} dispatch failed", ['match_id' => $matchId, 'error' => $error]);

            return false;
        }

        return true;
    }

    /**
     * Build relevant match data and identify participating members.
     *
     * @return array{array, \Illuminate\Support\Collection}
     */
    public function buildRelevantMatchData(array $matchDetails, $members): array
    {
        $players = collect([]);
        $matchMembers = collect();

        if (is_array($matchDetails['players'] ?? null)) {
            foreach ($matchDetails['players'] as $player) {
                $players->push([
                    'account_id' => $player['account_id'] ?? null,
                    'player_slot' => $player['player_slot'] ?? 0,
                    'hero_id' => $player['hero_id'] ?? 0,
                    'kills' => $player['kills'] ?? 0,
                    'deaths' => $player['deaths'] ?? 0,
                    'assists' => $player['assists'] ?? 0,
                    'hero_damage' => $player['hero_damage'] ?? 0,
                    'tower_damage' => $player['tower_damage'] ?? 0,
                    'hero_healing' => $player['hero_healing'] ?? 0,
                    'last_hits' => $player['last_hits'] ?? 0,
                    'denies' => $player['denies'] ?? 0,
                    'net_worth' => $player['net_worth'] ?? 0,
                    'gold_per_min' => $player['gold_per_min'] ?? 0,
                    'xp_per_min' => $player['xp_per_min'] ?? 0,
                    'level' => $player['level'] ?? 0,
                    'benchmarks' => $player['benchmarks'] ?? [],
                    'item_0' => $player['item_0'] ?? 0,
                    'item_1' => $player['item_1'] ?? 0,
                    'item_2' => $player['item_2'] ?? 0,
                    'item_3' => $player['item_3'] ?? 0,
                    'item_4' => $player['item_4'] ?? 0,
                    'item_5' => $player['item_5'] ?? 0,
                    'backpack_0' => $player['backpack_0'] ?? 0,
                    'backpack_1' => $player['backpack_1'] ?? 0,
                    'backpack_2' => $player['backpack_2'] ?? 0,
                    // Event/custom games: {team, winner}; null for normal matches
                    'custom_game' => $player['custom_game'] ?? null,
                ]);
            }

            $steamIds = $players->pluck('account_id')->filter()->map(function ($accountId) {
                return Member::convertAccountIdToSteamId($accountId);
            })->toArray();

            $matchMembers = $members->whereIn('steam_id', $steamIds);
        }

        // Extract only relevant data
        $relevantData = [
            'radiant_win' => $matchDetails['radiant_win'] ?? false,
            'game_mode' => $matchDetails['game_mode'] ?? null,
            'lobby_type' => $matchDetails['lobby_type'] ?? null,
            'duration' => $matchDetails['duration'] ?? null,
            'radiant_score' => $matchDetails['radiant_score'] ?? 0,
            'dire_score' => $matchDetails['dire_score'] ?? 0,
            'first_blood_time' => $matchDetails['first_blood_time'] ?? null,
            'players' => $players->toArray(),
        ];

        return [$relevantData, $matchMembers];
    }

    /**
     * Calculate the finished_at timestamp from match start_time and duration.
     */
    public function calculateFinishedAt(array $matchDetails): ?Carbon
    {
        if (! isset($matchDetails['start_time'], $matchDetails['duration'])) {
            return null;
        }

        return now()->setTimestamp($matchDetails['start_time'] + $matchDetails['duration']);
    }

    /**
     * @param  array<int, array>  $matches  GetMatchHistory entries
     * @param  Collection<int, Member>  $playerMembers  Member rows sharing one steam_id
     * @param  array<string, array>  $candidates
     */
    protected function collectCandidates(array $matches, Collection $playerMembers, ?Carbon $minimumMatchDate, array &$candidates): void
    {
        foreach ($matches as $match) {
            if (! isset($match['match_id'])) {
                continue;
            }

            $matchId = (string) $match['match_id'];

            // Respect minimum_match_date and each Member's created_at (the later of the two).
            if (isset($match['start_time'])) {
                $matchDate = now()->setTimestamp((int) $match['start_time']);

                $eligible = $playerMembers->contains(function (Member $member) use ($matchDate, $minimumMatchDate) {
                    $effectiveMinDate = $minimumMatchDate
                        ? ($minimumMatchDate->gt($member->created_at) ? $minimumMatchDate : $member->created_at)
                        : $member->created_at;

                    return $effectiveMinDate === null || $matchDate->gte($effectiveMinDate);
                });

                if (! $eligible) {
                    continue;
                }
            }

            $candidates[$matchId] ??= [
                'match_id' => $matchId,
                'match_seq_num' => isset($match['match_seq_num']) ? (int) $match['match_seq_num'] : null,
                'start_time' => isset($match['start_time']) ? (int) $match['start_time'] : null,
            ];
        }
    }

    /**
     * @param  array<string, array>  $candidates
     * @return array<string, array>
     */
    protected function withoutStored(array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $stored = [];

        foreach (array_chunk(array_keys($candidates), 500) as $chunk) {
            $stored = array_merge($stored, DotaMatch::whereIn('match_id', array_map('strval', $chunk))->pluck('match_id')->all());
        }

        foreach ($stored as $matchId) {
            unset($candidates[(string) $matchId]);
        }

        return $candidates;
    }

    protected function minimumMatchDate(): ?Carbon
    {
        $minimumMatchDate = Setting::get('minimum_match_date');

        return $minimumMatchDate ? Date::parse($minimumMatchDate) : null;
    }

    /**
     * 404 (or other non-quota failure): advance the retry ladder for this match.
     * 1, 2, 3, 5, 10, 15, 30 min, then hourly until 24 h after first seen, then gave_up.
     */
    protected function recordFailure(string $matchId, ?MatchFetchAttempt $attempt, array $candidate, OpenDotaResult $result): IngestResult
    {
        $attempt ??= new MatchFetchAttempt([
            'match_id' => $matchId,
            'attempts' => 0,
            'state' => MatchFetchAttempt::STATE_PENDING,
        ]);

        $firstSeen = $attempt->created_at ?? now();

        $attempt->match_seq_num ??= $candidate['match_seq_num'] ?? null;
        $attempt->attempts = (int) $attempt->attempts + 1;
        $attempt->last_status = $result->status;
        $attempt->last_error = SafeLog::sanitize($result->error ?? $result->outcome, 500);

        $giveUpAt = $firstSeen->copy()->addHours((int) config('dota.opendota.give_up_after_hours', 24));

        if (now()->gte($giveUpAt)) {
            $attempt->state = MatchFetchAttempt::STATE_GAVE_UP;
            $attempt->next_attempt_at = null;
        } else {
            $attempt->next_attempt_at = now()->addMinutes($this->retryDelayMinutes($attempt->attempts, $result));
        }

        $this->maybeNudge($attempt, $firstSeen, $result);
        $this->saveAttempt($attempt);

        if ($attempt->state === MatchFetchAttempt::STATE_GAVE_UP) {
            SafeLog::info('Gave up fetching Match details from OpenDota', [
                'match_id' => $matchId,
                'attempts' => $attempt->attempts,
                'last_status' => $attempt->last_status,
            ]);

            return new IngestResult(IngestResult::GAVE_UP);
        }

        return new IngestResult($result->isNotFound() ? IngestResult::NOT_FOUND : IngestResult::FAILED);
    }

    protected function retryDelayMinutes(int $attempts, OpenDotaResult $result): int
    {
        if ($result->outcome === OpenDotaResult::SERVER_ERROR) {
            return (int) config('dota.opendota.server_error_retry_minutes', 1);
        }

        $ladder = (array) config('dota.opendota.retry_ladder_minutes', [1, 2, 3, 5, 10, 15, 30]);

        return (int) ($ladder[$attempts - 1] ?? config('dota.opendota.retry_hourly_minutes', 60));
    }

    /**
     * Optional (DOTA_OPENDOTA_NUDGE): after 30 min of 404, ask OpenDota once to fetch the match.
     */
    protected function maybeNudge(MatchFetchAttempt $attempt, Carbon $firstSeen, OpenDotaResult $result): void
    {
        if (! config('dota.opendota.nudge_enabled', false)
            || ! $result->isNotFound()
            || $attempt->nudged_at !== null
            || $attempt->state !== MatchFetchAttempt::STATE_PENDING
            || $firstSeen->gt(now()->subMinutes((int) config('dota.opendota.nudge_after_minutes', 30)))
            || ! $this->openDota->canRequestParse()) {
            return;
        }

        $this->openDota->post("/api/request/{$attempt->match_id}");
        $attempt->nudged_at = now();
    }

    protected function findAttempt(string $matchId): ?MatchFetchAttempt
    {
        try {
            return MatchFetchAttempt::where('match_id', $matchId)->first();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function saveAttempt(MatchFetchAttempt $attempt): void
    {
        $error = null;

        try {
            $attempt->save();
        } catch (\Throwable $e) {
            $error = SafeLog::sanitize($e->getMessage());
        }

        if ($error !== null) {
            SafeLog::error('Failed to save match fetch attempt', ['match_id' => $attempt->match_id, 'error' => $error]);
        }
    }

    protected function deleteAttempt(string $matchId): void
    {
        try {
            MatchFetchAttempt::where('match_id', $matchId)->delete();
        } catch (\Throwable) {
            // Harmless: the match is stored, so it won't be fetched again.
        }
    }
}
