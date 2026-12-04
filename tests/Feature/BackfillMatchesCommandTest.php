<?php

use App\Enums\DestinationType;
use App\Jobs\EvaluateChallengesJob;
use App\Jobs\ProcessMatchNotification;
use App\Models\DotaMatch;
use App\Models\MatchFetchAttempt;
use App\Models\Member;
use App\Services\FonnteService;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('dota.discovery_sleep_seconds', 0);
    config()->set('services.steam.api_key', 'test-key');
    Http::preventStrayRequests();

    // Midday WIB, well before the 23:00 challenge review
    $this->travelTo(Carbon::parse('2026-11-15 12:00:00', 'Asia/Jakarta'));

    $this->member = Member::factory()->create([
        'created_at' => now()->subDays(30),
        'destination' => DestinationType::WhatsApp,
    ]);
    $this->accountId = Member::convertSteamIdToAccountId($this->member->steam_id);
});

/**
 * @param  array<string, int>  $startTimes  match_id => start_time
 */
function fakeBackfillApis(int $accountId, array $startTimes, bool $radiantWin = true): void
{
    Http::fake([
        'api.steampowered.com/*' => function (Request $request) use ($startTimes) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $startAt = isset($query['start_at_match_id']) ? (int) $query['start_at_match_id'] : PHP_INT_MAX;

            $matches = collect($startTimes)
                ->filter(fn ($start, $id) => (int) $id <= $startAt)
                ->sortKeysDesc()
                ->map(fn ($start, $id) => ['match_id' => (int) $id, 'match_seq_num' => (int) $id + 7, 'start_time' => $start])
                ->values()
                ->all();

            return Http::response(['result' => ['matches' => $matches]]);
        },
        'api.opendota.com/api/matches/*' => function (Request $request) use ($accountId, $startTimes, $radiantWin) {
            $id = basename($request->url());

            return Http::response([
                'match_id' => (int) $id,
                'start_time' => $startTimes[$id],
                'duration' => 1800,
                'radiant_win' => $radiantWin,
                'game_mode' => 22,
                'players' => [['account_id' => $accountId, 'player_slot' => 0, 'hero_id' => 1]],
            ]);
        },
    ]);
}

test('backfill dry run writes nothing and does not call OpenDota', function () {
    DotaMatch::factory()->create([
        'match_id' => '8000000001',
        'match_timestamp' => now()->subDays(2),
    ]);

    fakeBackfillApis($this->accountId, [
        '8000000003' => now()->subHours(3)->timestamp,
        '8000000002' => now()->subHours(30)->timestamp,
        '8000000001' => now()->subDays(2)->timestamp,
    ]);

    $this->artisan('matches:backfill', ['--dry-run' => true])
        ->expectsOutputToContain('2 match(es) would be backfilled')
        ->assertSuccessful();

    expect(DotaMatch::count())->toBe(1)
        ->and(MatchFetchAttempt::count())->toBe(0);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'api.opendota.com'));
});

test('backfill sends late notifications only for matches that ended within 24 hours', function () {
    Queue::fake();

    fakeBackfillApis($this->accountId, [
        '8000000013' => now()->subHours(3)->timestamp,   // ended 2.5 h ago -> late notification
        '8000000012' => now()->subHours(30)->timestamp,  // ended ~29.5 h ago -> silent
        '8000000011' => now()->subDays(5)->timestamp,    // before --since
    ], radiantWin: false); // member on Radiant loses

    $this->artisan('matches:backfill', ['--since' => now()->subDays(3)->timestamp])->assertSuccessful();

    expect(DotaMatch::pluck('match_id')->sort()->values()->all())->toBe(['8000000012', '8000000013'])
        ->and(DotaMatch::pluck('data_source')->unique()->all())->toBe(['backfill']);

    Queue::assertPushed(ProcessMatchNotification::class, 1);
    Queue::assertPushed(ProcessMatchNotification::class, fn ($job) => $job->dotaMatch->match_id === '8000000013' && $job->late === true);

    // Old loss: no Parse / AI analysis either
    expect(DotaMatch::where('match_id', '8000000012')->value('parse_status'))->toBe('skipped')
        ->and(DotaMatch::where('match_id', '8000000013')->value('parse_status'))->toBe('pending');

    // Challenges: today's day is still open, yesterday's was reviewed at 23:00
    Queue::assertPushed(EvaluateChallengesJob::class, 1);
    Queue::assertPushed(EvaluateChallengesJob::class, fn ($job) => $job->dotaMatch->match_id === '8000000013');

    // Rerun: nothing new
    $this->artisan('matches:backfill', ['--since' => now()->subDays(3)->timestamp])->assertSuccessful();
    Queue::assertPushed(ProcessMatchNotification::class, 1);
});

test('backfill defaults the lower bound to the newest stored match_timestamp', function () {
    Queue::fake();

    DotaMatch::factory()->create([
        'match_id' => '8000000021',
        'match_timestamp' => now()->subHours(10),
    ]);

    fakeBackfillApis($this->accountId, [
        '8000000022' => now()->subHours(2)->timestamp,
        '8000000021' => now()->subHours(10)->timestamp,
        '8000000020' => now()->subHours(20)->timestamp,
    ]);

    $this->artisan('matches:backfill')->assertSuccessful();

    expect(DotaMatch::pluck('match_id')->sort()->values()->all())->toBe(['8000000021', '8000000022']);
});

test('backfill does not run while matches:check holds the ingestion lock', function () {
    $lock = Cache::lock(\App\Services\MatchIngestion\MatchIngestService::LOCK, 60);
    $lock->get();

    Http::fake();

    $this->artisan('matches:backfill', ['--since' => now()->subDay()->timestamp])->assertFailed();

    Http::assertNothingSent();
    $lock->release();
});

test('late notification message carries the late label', function () {
    $match = DotaMatch::factory()->create([
        'match_id' => '8000000031',
        'finished_at' => Carbon::parse('2026-11-15 09:30:00', 'Asia/Jakarta'),
        'members' => [$this->member->id],
        'match_data' => [
            'radiant_win' => true,
            'game_mode' => 23,
            'duration' => 1440,
            'radiant_score' => 28,
            'dire_score' => 17,
            'players' => [['account_id' => $this->accountId, 'player_slot' => 0, 'hero_id' => 5, 'kills' => 1, 'deaths' => 1, 'assists' => 1]],
        ],
    ]);

    \App\Models\Destination::where('code', DestinationType::WhatsApp->value)->update(['target' => '628123456789']);

    $messages = [];
    mock(FonnteService::class)->shouldReceive('sendMessage')
        ->withArgs(function ($phone, $message) use (&$messages) {
            $messages[] = $message;

            return true;
        })
        ->andReturn(true);
    mock(TelegramService::class)->shouldReceive('sendMessage')->andReturn(true);

    (new ProcessMatchNotification($match, true))->handle(app(FonnteService::class), app(TelegramService::class), app(\App\Services\HeroService::class));
    (new ProcessMatchNotification($match->fresh()))->handle(app(FonnteService::class), app(TelegramService::class), app(\App\Services\HeroService::class));

    expect($messages[0])->toStartWith('⏰ __Notifikasi telat, match selesai 15/11 09:30__')
        ->and($messages[1])->not->toContain('Notifikasi telat');
});
