<?php

use App\Jobs\CheckParseStatus;
use App\Models\DotaMatch;
use App\Models\Member;
use App\Services\MatchIngestion\MatchIngestService;
use App\Services\OpenDotaParseService;
use App\Services\SteamApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * Shape of OpenDota match 9116112145 (Midway of Madness): game_mode 19, lobby_type 12,
 * 4 players on Radiant, no kills, per-player custom_game.
 */
function midwayOpenDotaDetails(array $accountIds, bool $winner = true): array
{
    $accountIds = array_pad($accountIds, 4, null);

    return [
        'match_id' => 9116112145,
        'start_time' => now()->subHour()->timestamp,
        'duration' => 2400,
        'radiant_win' => false,
        'game_mode' => 19,
        'lobby_type' => 12,
        'radiant_score' => 0,
        'dire_score' => 17,
        'players' => array_map(fn ($accountId, $i) => [
            'account_id' => $accountId,
            'player_slot' => $i,
            'hero_id' => 1 + $i,
            'kills' => 0,
            'deaths' => 3,
            'assists' => 0,
            'hero_damage' => 8000,
            'hero_healing' => 500,
            'custom_game' => ['team' => 2, 'winner' => $winner],
        ], $accountIds, array_keys($accountIds)),
    ];
}

function generalOpenDotaDetails(array $accountIds, bool $radiantWin = false): array
{
    return [
        'match_id' => 9000000001,
        'start_time' => now()->subHour()->timestamp,
        'duration' => 1800,
        'radiant_win' => $radiantWin,
        'game_mode' => 22,
        'lobby_type' => 7,
        'radiant_score' => 20,
        'dire_score' => 30,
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

function foundationMember(): Member
{
    return Member::factory()->create(['created_at' => now()->subDays(30)]);
}

test('ingest keeps lobby_type and per-player custom_game', function () {
    $member = foundationMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    [$data] = app(MatchIngestService::class)->buildRelevantMatchData(midwayOpenDotaDetails([$accountId]), collect([$member]));

    expect($data['lobby_type'])->toBe(12)
        ->and($data['players'][0]['custom_game'])->toBe(['team' => 2, 'winner' => true])
        ->and($data['players'][1]['custom_game'])->toBe(['team' => 2, 'winner' => true]);

    [$general] = app(MatchIngestService::class)->buildRelevantMatchData(generalOpenDotaDetails([$accountId]), collect([$member]));

    expect($general['lobby_type'])->toBe(7)
        ->and($general['players'][0])->toHaveKey('custom_game')
        ->and($general['players'][0]['custom_game'])->toBeNull();

    $legacy = generalOpenDotaDetails([$accountId]);
    unset($legacy['lobby_type']);
    [$legacyData] = app(MatchIngestService::class)->buildRelevantMatchData($legacy, collect([$member]));

    expect($legacyData)->toHaveKey('lobby_type')
        ->and($legacyData['lobby_type'])->toBeNull();
});

test('a won Midway match is stored as Won from custom_game and is not queued for parse', function () {
    $member = foundationMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    $result = app(MatchIngestService::class)->store('9116112145', midwayOpenDotaDetails([$accountId], winner: true), collect([$member]));

    expect($result->outcome)->toBe('Won')
        ->and($result->match->parse_status)->toBeNull();
});

test('a lost Midway match is not queued for parse either', function () {
    $member = foundationMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    $result = app(MatchIngestService::class)->store('9116112146', midwayOpenDotaDetails([$accountId], winner: false), collect([$member]));

    expect($result->outcome)->toBe('Lost')
        ->and($result->match->fresh()->parse_status)->toBeNull();
});

test('a lost general match is still queued for parse', function () {
    $member = foundationMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    $result = app(MatchIngestService::class)->store('9000000001', generalOpenDotaDetails([$accountId], radiantWin: false), collect([$member]));

    expect($result->outcome)->toBe('Lost')
        ->and($result->match->parse_status)->toBe('pending');
});

test('matchOutcome prefers the member custom_game.winner over radiant_win', function () {
    $member = foundationMember();
    $accountId = Member::convertSteamIdToAccountId($member->steam_id);

    $data = [
        'radiant_win' => false,
        'players' => [
            ['account_id' => $accountId, 'player_slot' => 0, 'custom_game' => ['team' => 2, 'winner' => true]],
        ],
    ];

    expect(DotaMatch::matchOutcome($data, [$member->id]))->toBe('Won');

    $data['radiant_win'] = true;
    $data['players'][0]['custom_game']['winner'] = false;

    expect(DotaMatch::matchOutcome($data, [$member->id]))->toBe('Lost');

    $data['players'][0]['custom_game'] = null;

    expect(DotaMatch::matchOutcome($data, [$member->id]))->toBe('Won');
});

test('DotaMatch classifies general and Midway matches', function () {
    $midway = DotaMatch::factory()->midwayOfMadness()->make();
    $ranked = DotaMatch::factory()->make(['match_data' => ['game_mode' => 22, 'lobby_type' => 7, 'players' => []]]);
    $legacyTurbo = DotaMatch::factory()->make(['match_data' => ['game_mode' => 23, 'players' => []]]);
    $practiceLobby = DotaMatch::factory()->make(['match_data' => ['game_mode' => 22, 'lobby_type' => 1, 'players' => []]]);

    expect($midway->isGeneralMatch())->toBeFalse()
        ->and($midway->isMidwayOfMadness())->toBeTrue()
        ->and($ranked->isGeneralMatch())->toBeTrue()
        ->and($ranked->isMidwayOfMadness())->toBeFalse()
        ->and($legacyTurbo->isGeneralMatch())->toBeTrue()
        ->and($practiceLobby->isGeneralMatch())->toBeFalse();
});

test('the default factory match is general', function () {
    foreach (range(1, 30) as $i) {
        expect(DotaMatch::factory()->make()->isGeneralMatch())->toBeTrue();
    }
});

test('the Midway factory state has the sample match shape', function () {
    $match = DotaMatch::factory()->midwayOfMadness()->create();
    $data = $match->match_data;

    expect($data['game_mode'])->toBe(19)
        ->and($data['lobby_type'])->toBe(12)
        ->and($data['players'])->toHaveCount(4)
        ->and(array_column($data['players'], 'player_slot'))->toBe([0, 1, 2, 3])
        ->and(array_sum(array_column($data['players'], 'kills')))->toBe(0)
        ->and($data['players'][0]['custom_game'])->toBe(['team' => 2, 'winner' => true]);
});

test('parse completion keeps lobby_type and custom_game in match_data', function () {
    Queue::fake();

    $match = DotaMatch::factory()->create([
        'match_id' => '9116112145',
        'parse_job_id' => 'job-midway',
        'parse_status' => 'pending',
    ]);

    $parseService = Mockery::mock(OpenDotaParseService::class);
    $parseService->shouldReceive('checkParseStatus')->with('job-midway')->andReturn(null);

    $steamApi = Mockery::mock(SteamApiService::class);
    // A general match carrying custom_game keeps the test independent of non-general parse guards.
    $details = generalOpenDotaDetails([52079951]);
    $details['players'][0]['custom_game'] = ['team' => 2, 'winner' => true];
    $steamApi->shouldReceive('getMatchDetails')->with('9116112145')->andReturn($details);

    (new CheckParseStatus($match))->handle($parseService, $steamApi);

    $stored = $match->fresh()->match_data;

    expect($stored['lobby_type'])->toBe(7)
        ->and($stored['players'][0]['custom_game'])->toBe(['team' => 2, 'winner' => true]);
});
