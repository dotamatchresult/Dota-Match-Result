<?php

use App\Enums\DestinationType;
use App\Jobs\CheckParseStatus;
use App\Jobs\RequestMatchParse;
use App\Jobs\RetryMatchParse;
use App\Models\Destination;
use App\Models\DotaMatch;
use App\Models\Member;
use App\Models\ProviderCircuit;
use App\Services\DailyChallenge\ChallengeReviewGuardService;
use App\Services\OpenDotaParseService;
use App\Services\SteamApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
});

function lossMatchForTwoWhatsAppMembers(array $attributes = []): DotaMatch
{
    $members = Member::factory()->count(2)->create(['destination' => DestinationType::WhatsApp]);

    return DotaMatch::factory()->create(array_merge([
        'created_at' => now()->subMinutes(3),
        'finished_at' => now()->subHours(2),
        'parse_status' => 'pending',
        'parse_retry_count' => 0,
        'match_data' => [
            'radiant_win' => true,
            'game_mode' => 22,
            'duration' => 1800,
            'players' => $members->values()->map(fn ($member, $i) => [
                'account_id' => Member::convertSteamIdToAccountId($member->steam_id),
                'player_slot' => 128 + $i,
                'hero_id' => 10 + $i,
            ])->all(),
        ],
        'members' => $members->pluck('id')->all(),
    ], $attributes));
}

function lowQuota(int $remainingDay = 100): void
{
    ProviderCircuit::create([
        'provider' => 'opendota',
        'state' => 'closed',
        'remaining_day' => $remainingDay,
        'quota_observed_at' => now(),
    ]);
}

test('parse request is deferred when remaining daily quota is below 500', function () {
    lowQuota(100);
    $match = lossMatchForTwoWhatsAppMembers();

    Http::fake();

    $this->artisan('matches:request-parses')->assertSuccessful();

    $match->refresh();
    expect($match->parse_status)->toBe('deferred')
        ->and($match->parse_retry_count)->toBe(0);

    Http::assertNothingSent();
});

test('RequestMatchParse job defers instead of failing when quota is low', function () {
    lowQuota(499);
    $match = lossMatchForTwoWhatsAppMembers();

    Http::fake();

    (new RequestMatchParse($match))->handle(app(OpenDotaParseService::class));

    expect($match->fresh()->parse_status)->toBe('deferred')
        ->and($match->fresh()->parse_retry_count)->toBe(0);
    Http::assertNothingSent();
});

test('a 429 on the parse request defers it and opens the breaker', function () {
    $match = lossMatchForTwoWhatsAppMembers();

    Http::fake([
        'api.opendota.com/api/request/*' => Http::response(['error' => 'daily api limit exceeded'], 429),
    ]);

    (new RequestMatchParse($match))->handle(app(OpenDotaParseService::class));

    expect($match->fresh()->parse_status)->toBe('deferred')
        ->and(ProviderCircuit::first()->state)->toBe('open');
});

test('deferred parses are requested again once quota is available', function () {
    Queue::fake();
    lowQuota(2500);
    $match = lossMatchForTwoWhatsAppMembers(['parse_status' => 'deferred', 'parse_retry_count' => 2]);

    $this->artisan('matches:request-parses')->assertSuccessful();

    Queue::assertPushed(RequestMatchParse::class, fn ($job) => $job->dotaMatch->is($match));
});

test('a stale quota reading from before the daily reset does not block parses', function () {
    ProviderCircuit::create([
        'provider' => 'opendota',
        'state' => 'closed',
        'remaining_day' => 10,
        'quota_observed_at' => now()->subDays(2),
    ]);

    expect(app(\App\Services\OpenDota\OpenDotaClient::class)->canRequestParse())->toBeTrue();
});

test('check parse status leaves the match parsing while the breaker is open', function () {
    Queue::fake();
    ProviderCircuit::create([
        'provider' => 'opendota',
        'state' => 'open',
        'open_until' => now()->addHour(),
    ]);

    $match = DotaMatch::factory()->create([
        'parse_status' => 'parsing',
        'parse_job_id' => 'job-1',
        'parse_retry_count' => 1,
    ]);

    (new CheckParseStatus($match))->handle(app(OpenDotaParseService::class), app(SteamApiService::class));

    expect($match->fresh()->parse_status)->toBe('parsing')
        ->and($match->fresh()->parse_retry_count)->toBe(1);
    Queue::assertNotPushed(RetryMatchParse::class);
});

test('deferred parses do not block the daily challenge review', function () {
    $destination = Destination::where('code', DestinationType::WhatsApp->value)->firstOrFail();
    $member = Member::factory()->create(['destination' => $destination->code]);

    DotaMatch::factory()->create([
        'finished_at' => now()->subHours(3),
        'members' => [$member->id],
        'parse_status' => 'deferred',
    ]);

    $decision = app(ChallengeReviewGuardService::class)->canReviewDestination($destination);

    expect($decision->allowed)->toBeTrue();
});
