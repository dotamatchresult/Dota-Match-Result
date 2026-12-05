<?php

use App\Models\DotaMatch;
use App\Models\Hero;
use App\Models\Member;
use App\Services\Notifications\MidwayOfMadnessMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

const MWM_STEAM_BASE = 76561197960265728;

/**
 * Picker that returns the first preferred option present in the pool, else the pool's first option.
 */
function mwmPicker(array $preferences = []): callable
{
    return function (array $options) use ($preferences): string {
        foreach ($preferences as $preferred) {
            if (in_array($preferred, $options, true)) {
                return $preferred;
            }
        }

        return $options[0];
    };
}

/**
 * Members Andi, Budi, Cici keyed by steam_id.
 */
function mwmMembers(array $names = ['Andi', 'Budi', 'Cici']): Collection
{
    return collect($names)->values()->map(fn (string $name, int $i) => Member::factory()->create([
        'steam_id' => (string) (76561198300000101 + $i),
        'name' => $name,
    ]))->keyBy('steam_id');
}

function mwmHeroes(): Collection
{
    foreach ([2 => 'Axe', 50 => 'Dazzle', 35 => 'Sniper', 1 => 'Anti-Mage'] as $id => $name) {
        Hero::firstOrCreate(['hero_id' => $id], ['name' => 'npc_dota_hero_'.$id, 'localized_name' => $name]);
    }

    return Hero::all()->keyBy('hero_id');
}

/**
 * Midway match: each stats row is [hero_id, deaths, hero_damage, hero_healing]; rows map to
 * member i (by slot), and `$randoms` non-member players are appended.
 *
 * @param  array<int, array{0:int,1:int,2:int,3:int}>  $stats
 */
function mwmMatch(Collection $members, array $stats, array $overrides = [], int $randoms = 1, ?bool $winner = true): DotaMatch
{
    $memberList = $members->values();
    $players = [];

    foreach ($stats as $i => [$heroId, $deaths, $damage, $healing]) {
        $players[] = [
            'account_id' => (int) ($memberList[$i]->steam_id - MWM_STEAM_BASE),
            'player_slot' => $i,
            'hero_id' => $heroId,
            'kills' => 0,
            'deaths' => $deaths,
            'assists' => 0,
            'hero_damage' => $damage,
            'hero_healing' => $healing,
            'custom_game' => $winner === null ? null : ['team' => 2, 'winner' => $winner],
        ];
    }

    for ($r = 0; $r < $randoms; $r++) {
        $players[] = [
            'account_id' => null,
            'player_slot' => count($players),
            'hero_id' => 1,
            'kills' => 0,
            'deaths' => 9,
            'assists' => 0,
            'hero_damage' => 99000,
            'hero_healing' => 99000,
            'custom_game' => $winner === null ? null : ['team' => 2, 'winner' => $winner],
        ];
    }

    return DotaMatch::factory()->create([
        'members' => $memberList->pluck('id')->all(),
        'match_data' => array_merge([
            'radiant_win' => false,
            'game_mode' => 19,
            'lobby_type' => 12,
            'duration' => 2400,
            'radiant_score' => 0,
            'dire_score' => 17,
            'players' => $players,
        ], $overrides),
    ]);
}

function mwmExampleStats(): array
{
    return [
        [2, 6, 8000, 5400],    // Andi — Axe
        [50, 0, 12234, 1300],  // Budi — Dazzle
        [35, 4, 11000, 2700],  // Cici — Sniper
    ];
}

function mwmFormat(DotaMatch $match, Collection $members, ?callable $picker = null, string $type = 'whatsapp'): string
{
    return (new MidwayOfMadnessMessage($picker ?? mwmPicker()))->format($match, $members, mwmHeroes(), $type);
}

test('renders the full midway message matching the plan example', function () {
    $members = mwmMembers();
    $match = mwmMatch($members, mwmExampleStats());

    $picker = mwmPicker(['Badut Jowo', 'Hobi Mati', 'Dokter Jaga', 'Tukang Gebuk']);

    expect(mwmFormat($match, $members, $picker))->toBe(implode("\n", [
        '🎪 **MIDWAY OF MADNESS**',
        '__(40 menit · 3 member + 1 random)__',
        '',
        '✅ Lolos juga akhirnya.',
        '',
        '🎟️ **Badut Jowo**',
        '- **Andi** (Axe) — ☠️ 6 · ⚔️ 8k · 💉 5.4k',
        '- **Budi** (Dazzle) — ☠️ 0 · ⚔️ 12.2k · 💉 1.3k',
        '- **Cici** (Sniper) — ☠️ 4 · ⚔️ 11k · 💉 2.7k',
        '',
        '📜 **Catatan Belakang Panggung**',
        '🪦 **Hobi Mati** — Axe (6×)',
        '🩹 **Dokter Jaga** — Axe (5.4k heal)',
        '🔨 **Tukang Gebuk** — Dazzle (12.2k dmg)',
    ]));
});

test('loss is prefixed with a cross and uses the lose pool', function () {
    $members = mwmMembers();
    $match = mwmMatch($members, mwmExampleStats(), [], 1, false);

    expect(mwmFormat($match, $members))
        ->toContain("❌ Buang-buang waktu aja.\n")
        ->not->toContain('✅');
});

test('override precedence picks the right pool', function (?bool $won, int $duration, array $deaths, string $expectedLine) {
    $members = mwmMembers();
    $stats = mwmExampleStats();
    foreach ($deaths as $i => $d) {
        $stats[$i][1] = $d;
    }
    $match = mwmMatch($members, $stats, ['duration' => $duration], 1, $won);

    expect(mwmFormat($match, $members))->toContain($expectedLine."\n");
})->with([
    'win with no deaths beats long' => [true, 3900, [0, 0, 0], '✅ Nggak ada yang mati, tumben.'],
    'short loss' => [false, 480, [1, 2, 3], '❌ Cuma 8 menit, ngapain aja tadi.'],
    'long loss' => [false, 3900, [1, 2, 3], '❌ 65 menit, udah kayak lembur kantor.'],
    'long win with deaths' => [true, 3900, [1, 0, 0], '✅ 65 menit, udah kayak lembur kantor.'],
    '50 minutes is not long yet' => [false, 3000, [1, 2, 3], '❌ Buang-buang waktu aja.'],
    'short win is a normal win' => [true, 480, [1, 0, 0], '✅ Lolos juga akhirnya.'],
    'loss with no deaths is a normal loss' => [false, 1800, [0, 0, 0], '❌ Buang-buang waktu aja.'],
    'normal win' => [true, 1800, [1, 2, 3], '✅ Lolos juga akhirnya.'],
]);

test('subtitle omits random part when every player is a member', function () {
    $members = mwmMembers(['Andi', 'Budi', 'Cici', 'Dedi']);
    $stats = [...mwmExampleStats(), [1, 1, 1000, 0]];
    $match = mwmMatch($members, $stats, ['duration' => 1530], 0);

    expect(mwmFormat($match, $members))->toContain("__(26 menit · 4 member)__\n");
});

test('subtitle counts random players', function () {
    $members = mwmMembers(['Andi', 'Budi']);
    $match = mwmMatch($members, array_slice(mwmExampleStats(), 0, 2), [], 2);

    expect(mwmFormat($match, $members))->toContain('__(40 menit · 2 member + 2 random)__');
});

test('awards name the hero, never the player, and fall back to hero id', function () {
    $members = mwmMembers(['Andi']);
    $match = mwmMatch($members, [[999, 3, 4000, 500]]);

    $message = mwmFormat($match, $members);

    expect($message)
        ->toContain('- **Andi** (Hero #999) — ☠️ 3 · ⚔️ 4k · 💉 500')
        ->toContain('🪦 **Langganan Kuburan** — Hero #999 (3×)')
        ->toContain('🩹 **BPJS Keliling** — Hero #999 (500 heal)')
        ->toContain('🔨 **Paling Galak** — Hero #999 (4k dmg)')
        ->not->toContain('— Andi');
});

test('an award is hidden when no member has a value above zero', function () {
    $members = mwmMembers();
    $match = mwmMatch($members, [[2, 0, 8000, 0], [50, 0, 12234, 0], [35, 0, 11000, 0]]);

    expect(mwmFormat($match, $members))
        ->toContain('📜 **Catatan Belakang Panggung**')
        ->toContain('🔨 **Paling Galak** — Dazzle (12.2k dmg)')
        ->not->toContain('🪦')
        ->not->toContain('🩹');
});

test('the backstage section is hidden when all awards are hidden', function () {
    $members = mwmMembers();
    $match = mwmMatch($members, [[2, 0, 0, 0], [50, 0, 0, 0], [35, 0, 0, 0]]);

    $message = mwmFormat($match, $members);

    expect($message)
        ->not->toContain('Catatan Belakang Panggung')
        ->toEndWith('- **Cici** (Sniper) — ☠️ 0');
});

test('damage column is hidden when no member has hero damage', function () {
    $members = mwmMembers();
    $match = mwmMatch($members, [[2, 6, 0, 5400], [50, 0, 0, 0], [35, 4, 0, 2700]]);

    expect(mwmFormat($match, $members))
        ->not->toContain('⚔️')
        ->toContain('- **Andi** (Axe) — ☠️ 6 · 💉 5.4k')
        ->toContain('- **Budi** (Dazzle) — ☠️ 0 · 💉 0');
});

test('ties go to the first member in cast order', function () {
    $members = mwmMembers();
    // Players stored out of slot order: Cici (slot 0) is first in cast order.
    $match = mwmMatch($members, [[2, 5, 9000, 700], [50, 5, 9000, 700], [35, 5, 9000, 700]]);
    $data = $match->match_data;
    $data['players'][0]['player_slot'] = 2;
    $data['players'][2]['player_slot'] = 0;
    $match->update(['match_data' => $data]);

    $message = mwmFormat($match->fresh(), $members);

    expect($message)
        ->toContain('🪦 **Langganan Kuburan** — Sniper (5×)')
        ->toContain('🩹 **BPJS Keliling** — Sniper (700 heal)')
        ->toContain('🔨 **Paling Galak** — Sniper (9k dmg)')
        ->and(strpos($message, '**Cici**'))->toBeLessThan(strpos($message, '**Budi**'))
        ->and(strpos($message, '**Budi**'))->toBeLessThan(strpos($message, '**Andi**'));
});

test('win or loss comes from custom_game winner, not radiant_win', function () {
    $members = mwmMembers();
    $match = mwmMatch($members, mwmExampleStats(), ['radiant_win' => false], 1, true);

    expect(mwmFormat($match, $members))->toContain('✅ ');
});

test('win or loss falls back to outcome when custom_game is missing', function (bool $radiantWin, string $prefix) {
    $members = mwmMembers();
    $match = mwmMatch($members, mwmExampleStats(), ['radiant_win' => $radiantWin], 1, null);

    expect(mwmFormat($match, $members))->toContain("\n\n{$prefix} ");
})->with([
    'radiant won' => [true, '✅'],
    'radiant lost' => [false, '❌'],
]);

test('telegram variant escapes member and hero names', function () {
    $members = mwmMembers(['An_di']);
    Hero::create(['hero_id' => 77, 'name' => 'npc_dota_hero_x', 'localized_name' => 'Lone_Druid']);
    $match = mwmMatch($members, [[77, 2, 3000, 100]]);

    expect(mwmFormat($match, $members, null, 'telegram'))
        ->toContain('- **An\_di** (Lone\_Druid) — ☠️ 2')
        ->toContain('— Lone\_Druid (2×)');
});

test('uses a random picker by default', function () {
    $members = mwmMembers();
    $match = mwmMatch($members, mwmExampleStats());

    $message = (new MidwayOfMadnessMessage)->format($match, $members, mwmHeroes());

    expect($message)->toStartWith('🎪 **MIDWAY OF MADNESS**');
});
