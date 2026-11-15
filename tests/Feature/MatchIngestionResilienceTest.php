<?php

use App\Enums\DestinationType;
use App\Jobs\EvaluateChallengesJob;
use App\Jobs\ProcessMatchNotification;
use App\Models\DotaMatch;
use App\Models\MatchFetchAttempt;
use App\Models\Member;
use App\Models\ProviderCircuit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('dota.discovery_sleep_seconds', 0);
    config()->set('services.steam.api_key', 'test-key');
    config()->set('dota.opendota.nudge_enabled', false);
    Http::preventStrayRequests();
});

/**
 * Steam GetMatchHistory fake: map of account_id => list of match ids (started 1 h ago).
 */
function fakeSteamHistory(array $matchesByAccount): Closure
{
    return function (Request $request) use ($matchesByAccount) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $ids = $matchesByAccount[(int) ($query['account_id'] ?? 0)] ?? [];

        return Http::response(['result' => ['matches' => array_map(fn ($id) => [
            'match_id' => (int) $id,
            'match_seq_num' => (int) $id + 1000,
            'start_time' => now()->subHour()->timestamp,
        ], $ids)]]);
    };
}

function openDotaMatch(string $matchId, array $accountIds, bool $radiantWin = true): array
{
    return [
        'match_id' => (int) $matchId,
        'start_time' => now()->subHour()->timestamp,
        'duration' => 1800,
        'radiant_win' => $radiantWin,
        'game_mode' => 22,
        'radiant_score' => 30,
        'dire_score' => 20,
        'players' => array_map(fn ($accountId, $i) => [
            'account_id' => $accountId,
            'player_slot' => $i,
            'hero_id' => 1 + $i,
            'kills' => 5,
            'deaths' => 2,
            'assists' => 7,
        ], $accountIds, array_keys($accountIds)),
    ];
}

function openDotaRequests(): int
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.opendota.com'))->count();
}

function trackedMember(array $attributes = []): Member
{
    return Member::factory()->create(array_merge([
        'created_at' => now()->subDays(30),
        'destination' => DestinationType::WhatsApp,
    ], $attributes));
}

test('404 from OpenDota follows the retry ladder and is not re-fetched before next_attempt_at', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000001']]),
        'api.opendota.com/*' => Http::response(['error' => 'Not Found'], 404),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    $attempt = MatchFetchAttempt::where('match_id', '9000000001')->firstOrFail();
    expect($attempt->attempts)->toBe(1)
        ->and($attempt->state)->toBe('pending')
        ->and($attempt->last_status)->toBe(404)
        ->and($attempt->match_seq_num)->toBe(9000001001)
        ->and($attempt->next_attempt_at->timestamp)->toBe(now()->addMinute()->timestamp)
        ->and(openDotaRequests())->toBe(1);

    // Same minute: no new OpenDota request
    $this->artisan('matches:check')->assertSuccessful();
    expect(openDotaRequests())->toBe(1);

    // After 1 minute: second attempt, next step is 2 minutes
    $this->travel(61)->seconds();
    $this->artisan('matches:check')->assertSuccessful();

    $attempt->refresh();
    expect(openDotaRequests())->toBe(2)
        ->and($attempt->attempts)->toBe(2)
        ->and($attempt->next_attempt_at->timestamp)->toBe(now()->addMinutes(2)->timestamp);

    // 1 minute later is still inside the 2-minute window
    $this->travel(61)->seconds();
    $this->artisan('matches:check')->assertSuccessful();
    expect(openDotaRequests())->toBe(2);

    expect(DotaMatch::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('success after 404s stores the match and deletes the attempt row', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    MatchFetchAttempt::create([
        'match_id' => '9000000002',
        'attempts' => 3,
        'state' => 'pending',
        'next_attempt_at' => now()->subMinute(),
        'last_status' => 404,
    ]);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000002']]),
        'api.opendota.com/api/matches/9000000002' => Http::response(openDotaMatch('9000000002', [$accountId])),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    $match = DotaMatch::where('match_id', '9000000002')->firstOrFail();
    expect($match->data_source)->toBe('opendota')
        ->and($match->members)->toBe([$member->id])
        ->and(MatchFetchAttempt::count())->toBe(0);

    Queue::assertPushed(ProcessMatchNotification::class, 1);
    Queue::assertPushed(EvaluateChallengesJob::class, 1);
});

test('match is marked gave_up after 24 hours of 404 and then never fetched again', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    $attempt = MatchFetchAttempt::create([
        'match_id' => '9000000003',
        'attempts' => 28,
        'state' => 'pending',
        'next_attempt_at' => now()->subMinute(),
    ]);
    $attempt->forceFill(['created_at' => now()->subHours(24)->subMinute()])->save();

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000003']]),
        'api.opendota.com/*' => Http::response(['error' => 'Not Found'], 404),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    $attempt->refresh();
    expect($attempt->state)->toBe('gave_up')
        ->and($attempt->attempts)->toBe(29)
        ->and($attempt->next_attempt_at)->toBeNull()
        ->and(openDotaRequests())->toBe(1);

    $this->travel(2)->hours();
    $this->artisan('matches:check')->assertSuccessful();

    expect(openDotaRequests())->toBe(1);
    Queue::assertNothingPushed();
});

test('first OpenDota attempt waits until 3 minutes after a known match end', function () {
    $member = trackedMember();
    $members = Member::get();

    Http::fake(['api.opendota.com/*' => Http::response([], 500)]);

    $ingest = app(\App\Services\MatchIngestion\MatchIngestService::class);
    $result = $ingest->ingest([
        'match_id' => '9000000004',
        'end_time' => now()->subMinute()->timestamp,
    ], $members);

    expect($result->status)->toBe('waiting')
        ->and(openDotaRequests())->toBe(0)
        ->and(MatchFetchAttempt::where('match_id', '9000000004')->first()->next_attempt_at->timestamp)
        ->toBe(now()->addMinutes(2)->timestamp);
});

test('a daily 429 opens the breaker and the next run sends zero requests to OpenDota', function () {
    Queue::fake();
    // 10:00 UTC; the free-tier day resets at UTC midnight (07:00 WIB)
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-15 10:00:00', 'UTC')->setTimezone(config('app.timezone')));

    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000011', '9000000012']]),
        'api.opendota.com/*' => Http::response(['error' => 'daily api limit exceeded'], 429, [
            'X-Rate-Limit-Remaining-Day' => '-2129',
        ]),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    // Stops after the first 429: the second match is not requested and no attempt is counted
    expect(openDotaRequests())->toBe(1)
        ->and(MatchFetchAttempt::count())->toBe(0);

    $circuit = ProviderCircuit::where('provider', 'opendota')->firstOrFail();
    expect($circuit->state)->toBe('open')
        ->and($circuit->open_reason)->toBe('daily_limit')
        ->and($circuit->remaining_day)->toBe(-2129)
        ->and($circuit->open_until->toIso8601String())->toBe('2026-11-16T07:00:00+07:00');

    $this->travel(5)->minutes();
    $this->artisan('matches:check')->assertSuccessful();

    // Zero OpenDota requests on the next run (still only the first one recorded)
    expect(openDotaRequests())->toBe(1);
    Queue::assertNothingPushed();
});

test('remaining-day 0 header on a 200 opens the breaker without a 429', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000021', '9000000022']]),
        'api.opendota.com/api/matches/9000000021' => Http::response(openDotaMatch('9000000021', [$accountId]), 200, [
            'X-Rate-Limit-Remaining-Day' => '0',
            'X-Rate-Limit-Remaining-Minute' => '50',
        ]),
        'api.opendota.com/*' => Http::response(openDotaMatch('9000000022', [$accountId])),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    expect(DotaMatch::pluck('match_id')->all())->toBe(['9000000021'])
        ->and(openDotaRequests())->toBe(1);

    $circuit = ProviderCircuit::where('provider', 'opendota')->firstOrFail();
    expect($circuit->state)->toBe('open')
        ->and($circuit->remaining_day)->toBe(0)
        ->and($circuit->remaining_minute)->toBe(50)
        ->and($circuit->open_until->isFuture())->toBeTrue();

    Queue::assertPushed(ProcessMatchNotification::class, 1);
});

test('three consecutive 5xx open the breaker for 5 minutes', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000031', '9000000032', '9000000033', '9000000034']]),
        'api.opendota.com/*' => Http::response('Bad Gateway', 502),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    expect(openDotaRequests())->toBe(3);

    $circuit = ProviderCircuit::where('provider', 'opendota')->firstOrFail();
    expect($circuit->state)->toBe('open')
        ->and($circuit->open_reason)->toBe('failures')
        ->and($circuit->consecutive_failures)->toBe(3)
        ->and($circuit->open_until->timestamp)->toBe(now()->addMinutes(5)->timestamp);

    // Each failed match got a short backoff
    expect(MatchFetchAttempt::where('last_status', 502)->count())->toBe(3);

    // Still open 4 minutes later: no requests
    $this->travel(4)->minutes();
    $this->artisan('matches:check')->assertSuccessful();
    expect(openDotaRequests())->toBe(3);

    // After 5 minutes a probe goes out again
    $this->travel(2)->minutes();
    $this->artisan('matches:check')->assertSuccessful();
    expect(openDotaRequests())->toBeGreaterThan(3);
});

test('a throwing logger does not fail matches:check and later matches are still processed', function () {
    Queue::fake();

    $failing = trackedMember();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);
    $failingAccountId = Member::convertSteamIdToAccountId($failing->steam_id);

    Log::shouldReceive('error', 'warning', 'info', 'debug', 'notice', 'critical', 'alert', 'emergency', 'log')
        ->andThrow(new UnexpectedValueException('The stream or file "laravel.log" could not be opened: Permission denied'));

    Http::fake([
        'api.steampowered.com/*' => function (Request $request) use ($failingAccountId, $accountId) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if ((int) $query['account_id'] === $failingAccountId) {
                return Http::response('Internal Server Error', 500);
            }

            return fakeSteamHistory([$accountId => ['9000000041', '9000000042']])($request);
        },
        // First match fails with a 5xx (logged path), second one succeeds
        'api.opendota.com/api/matches/9000000041' => Http::response('rate', 503),
        'api.opendota.com/api/matches/9000000042' => Http::response(openDotaMatch('9000000042', [$accountId])),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    expect(DotaMatch::where('match_id', '9000000042')->exists())->toBeTrue()
        ->and(MatchFetchAttempt::where('match_id', '9000000041')->exists())->toBeTrue();
    Queue::assertPushed(ProcessMatchNotification::class, 1);
});

test('a notification job that throws does not stop the loop', function () {
    // Sync queue: jobs run inline. Matches without tracked members make ProcessMatchNotification throw.
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000051', '9000000052']]),
        'api.opendota.com/*' => fn (Request $request) => Http::response(openDotaMatch(basename($request->url()), [123])),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    expect(DotaMatch::whereIn('match_id', ['9000000051', '9000000052'])->count())->toBe(2);
});

test('two member rows of one Player in a party match produce one row and one notification dispatch', function () {
    Queue::fake();

    $whatsApp = trackedMember(['steam_id' => '76561198052079950', 'destination' => DestinationType::WhatsApp]);
    $telegram = trackedMember(['steam_id' => '76561198052079950', 'destination' => DestinationType::Telegram]);
    $friend = trackedMember(['steam_id' => '76561198052079960', 'destination' => DestinationType::WhatsApp]);

    $accountA = Member::convertSteamIdToAccountId($whatsApp->steam_id);
    $accountB = Member::convertSteamIdToAccountId($friend->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountA => ['9000000061'], $accountB => ['9000000061']]),
        'api.opendota.com/*' => Http::response(openDotaMatch('9000000061', [$accountA, $accountB])),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    // Discovery is once per Player (2 Steam calls for 3 member rows); one Match details call
    expect(Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.steampowered.com'))->count())->toBe(2)
        ->and(openDotaRequests())->toBe(1);

    $match = DotaMatch::where('match_id', '9000000061')->firstOrFail();
    expect(DotaMatch::count())->toBe(1)
        ->and(collect($match->members)->sort()->values()->all())
        ->toBe(collect([$whatsApp->id, $telegram->id, $friend->id])->sort()->values()->all());

    Queue::assertPushed(ProcessMatchNotification::class, 1);

    // Re-run: nothing new is fetched or dispatched
    $this->artisan('matches:check')->assertSuccessful();

    expect(openDotaRequests())->toBe(1)
        ->and(DotaMatch::count())->toBe(1);
    Queue::assertPushed(ProcessMatchNotification::class, 1);
});

test('a concurrent insert of the same match is swallowed and not notified twice', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000071']]),
        'api.opendota.com/*' => function () use ($accountId) {
            // Another process stores the match while this one waits for OpenDota
            DotaMatch::factory()->create(['match_id' => '9000000071']);

            return Http::response(openDotaMatch('9000000071', [$accountId]));
        },
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    expect(DotaMatch::where('match_id', '9000000071')->count())->toBe(1)
        ->and(MatchFetchAttempt::count())->toBe(0);
    Queue::assertNotPushed(ProcessMatchNotification::class);
    Queue::assertNotPushed(EvaluateChallengesJob::class);
});

test('with DOTA_OPENDOTA_NUDGE on, a match 404 for 30 minutes is nudged once', function () {
    Queue::fake();
    config()->set('dota.opendota.nudge_enabled', true);

    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    $attempt = MatchFetchAttempt::create([
        'match_id' => '9000000081',
        'attempts' => 7,
        'state' => 'pending',
        'next_attempt_at' => now()->subMinute(),
    ]);
    $attempt->forceFill(['created_at' => now()->subMinutes(31)])->save();

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000081']]),
        'api.opendota.com/api/matches/*' => Http::response(['error' => 'Not Found'], 404),
        'api.opendota.com/api/request/*' => Http::response(['job' => ['jobId' => 1]]),
    ]);

    $this->artisan('matches:check')->assertSuccessful();
    $this->travel(2)->hours();
    $this->artisan('matches:check')->assertSuccessful();

    $nudges = Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/api/request/9000000081'));
    expect($nudges)->toHaveCount(1)
        ->and($attempt->fresh()->nudged_at)->not->toBeNull();
});

test('constants sync goes through the OpenDota breaker', function () {
    ProviderCircuit::create([
        'provider' => 'opendota',
        'state' => 'open',
        'open_until' => now()->addHour(),
        'open_reason' => 'daily_limit',
    ]);

    Http::fake();

    expect(app(\App\Services\HeroService::class)->syncHeroes())->toBeFalse()
        ->and(app(\App\Services\ItemService::class)->syncItems())->toBeFalse()
        ->and(app(\App\Services\HeroAbilityService::class)->sync())->toBeFalse();

    Http::assertNothingSent();
});

test('a minute-limit 429 without quota headers opens the breaker for 60 s only', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000091']]),
        'api.opendota.com/*' => Http::response(['error' => 'minute rate limit exceeded'], 429),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    $circuit = ProviderCircuit::where('provider', 'opendota')->firstOrFail();
    expect($circuit->state)->toBe('open')
        ->and($circuit->open_reason)->toBe('minute_limit')
        ->and($circuit->open_until->lte(now()->addSeconds(60)))->toBeTrue();
});

test('a match stored hours after it ended gets a Late notification', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    $details = openDotaMatch('9000000092', [$accountId]);
    $details['start_time'] = now()->subHours(8)->timestamp;

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000092']]),
        'api.opendota.com/*' => Http::response($details),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    Queue::assertPushed(ProcessMatchNotification::class, fn ($job) => $job->late === true);
});

test('a fresh match is not labelled late', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000093']]),
        'api.opendota.com/*' => Http::response(openDotaMatch('9000000093', [$accountId])),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    Queue::assertPushed(ProcessMatchNotification::class, fn ($job) => $job->late === false);
});

test('a match that ended more than 24 h ago is stored silently', function () {
    Queue::fake();
    $member = trackedMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    $details = openDotaMatch('9000000094', [$accountId], radiantWin: false);
    $details['start_time'] = now()->subHours(26)->timestamp;

    Http::fake([
        'api.steampowered.com/*' => fakeSteamHistory([$accountId => ['9000000094']]),
        'api.opendota.com/*' => Http::response($details),
    ]);

    $this->artisan('matches:check')->assertSuccessful();

    expect(DotaMatch::where('match_id', '9000000094')->value('parse_status'))->toBe('skipped');
    Queue::assertNotPushed(ProcessMatchNotification::class);
});
