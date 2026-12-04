<?php

namespace App\Services\Notifications;

use App\Models\DotaMatch;
use App\Models\Member;
use App\Services\TelegramService;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Hard-coded notification for a Midway of Madness (game_mode 19) event match.
 * See docs/features/plans/01-event-match-handling.md, "Midway of Madness message".
 */
class MidwayOfMadnessMessage
{
    private const POOLS = [
        'win' => [
            'Lolos. Cogliacci rugi bandar hari ini.',
            'Menang. Monsternya disuruh lembur besok.',
            'Selamat sampai pintu keluar. Souvenir boleh dibawa pulang.',
            'Menang tipis. Yang penting nggak jadi atraksi baru.',
            'Menang. Ringmaster lagi ngitung ulang budget.',
            'Beres. Bogg Shuggoth batal makan malam.',
        ],
        'lose' => [
            'Kalah. Silakan antre beli karcis lagi.',
            'Rontok. Pertunjukan lanjut tanpa kalian.',
            'Tumbang semua. Cogliacci nambah stok mayat.',
            'Mati berjamaah. Ringmaster tepuk tangan pelan.',
            'Kalah. Karcis nggak bisa di-refund.',
            'Nggak kuat. Pulang aja, besok kerja.',
        ],
        'no_deaths' => [
            'Nol kematian. Cogliacci salah setel tingkat kesulitan.',
            'Nggak ada yang tumbang. Tim medis karnaval nganggur.',
            'Zero death. Monster karnavalnya masih magang.',
        ],
        'short_loss' => [
            'Cuma {m} menit. Karcisnya belum sempat disobek.',
            '{m} menit doang. Lebih lama loading-nya.',
            'Baru {m} menit udah diusir.',
        ],
        'long' => [
            '{m} menit di dalam. Satpam karnaval udah ganti shift.',
            '{m} menit. Kalian nyasar atau betah?',
            '{m} menit. Cogliacci aja udah ngantuk.',
        ],
        'cast_heading' => ['Para Pemeran', 'Para Badut', 'Badut Jowo'],
        'award_deaths' => ['Tumbal Karnaval', 'Langganan Respawn', 'Karcis Terusan Mati'],
        'award_healing' => ['Petugas P3K', 'Tukang Tambal Nyawa', 'BPJS Karnaval'],
        'award_damage' => ['Tukang Gebuk', 'Algojo Wahana', 'Perusak Properti'],
    ];

    /** @var callable(array<int, string>): string */
    private $picker;

    /**
     * @param  (callable(array<int, string>): string)|null  $picker  Chooses one line from a pool
     */
    public function __construct(?callable $picker = null)
    {
        $this->picker = $picker ?? fn (array $options): string => Arr::random($options);
    }

    /**
     * @param  Collection  $members  Participating members keyed by steam_id
     * @param  Collection  $heroes  Hero models keyed by hero_id
     * @param  string  $type  'whatsapp' or 'telegram' (Telegram escapes dynamic content)
     */
    public function format(DotaMatch $match, Collection $members, Collection $heroes, string $type = 'whatsapp'): string
    {
        $matchData = $match->match_data ?? [];
        $players = $matchData['players'] ?? [];
        $cast = $this->cast($players, $members, $heroes, $type);

        if ($cast === []) {
            throw new \Exception('No tracked members found in match');
        }

        $minutes = (int) round(($matchData['duration'] ?? 0) / 60);
        $won = $this->membersWon($match, $cast);
        $randoms = count($players) - count($cast);

        $subtitle = "{$minutes} menit · ".count($cast).' member'.($randoms > 0 ? " + {$randoms} random" : '');

        $message = "🎪 **MIDWAY OF MADNESS**\n";
        $message .= "__({$subtitle})__\n\n";
        $message .= ($won ? '✅ ' : '❌ ').$this->resultLine($won, $minutes, $cast)."\n\n";

        $message .= '🎟️ **'.$this->pick('cast_heading')."**\n";
        foreach ($cast as $row) {
            $message .= "- **{$row['name']}** ({$row['hero']}) — ☠️ {$row['deaths']} · ⚔️ ".self::formatNumber($row['hero_damage'])
                .' · 💉 '.self::formatNumber($row['hero_healing'])."\n";
        }

        $awards = array_filter([
            $this->award($cast, 'deaths', '🪦', 'award_deaths', fn (int $n) => "{$n}×"),
            $this->award($cast, 'hero_healing', '🩹', 'award_healing', fn (int $n) => self::formatNumber($n).' heal'),
            $this->award($cast, 'hero_damage', '🔨', 'award_damage', fn (int $n) => self::formatNumber($n).' dmg'),
        ]);

        if ($awards !== []) {
            $message .= "\n📜 **Catatan Belakang Panggung**\n".implode("\n", $awards);
        }

        return trim($message);
    }

    /**
     * Same k-notation as WeeklySummaryCommand::formatNumber(): 8000 → 8k, 12234 → 12.2k.
     */
    public static function formatNumber(int $number): string
    {
        if ($number >= 1000) {
            $formatted = round($number / 1000, 1);

            if ($formatted == floor($formatted)) {
                return floor($formatted).'k';
            }

            return $formatted.'k';
        }

        return (string) $number;
    }

    /**
     * Member players ordered by player_slot.
     *
     * @return array<int, array{name: string, hero: string, deaths: int, hero_damage: int, hero_healing: int, slot: int, winner: mixed}>
     */
    private function cast(array $players, Collection $members, Collection $heroes, string $type): array
    {
        $cast = [];

        foreach ($players as $player) {
            $accountId = $player['account_id'] ?? null;

            if (! $accountId) {
                continue;
            }

            $member = $members->get(Member::convertAccountIdToSteamId($accountId));

            if (! $member) {
                continue;
            }

            $heroId = $player['hero_id'] ?? 0;
            $heroName = $heroes->get($heroId)?->localized_name ?? "Hero #{$heroId}";
            $name = $member->name;

            if ($type === 'telegram') {
                $heroName = TelegramService::escapeMarkdown($heroName);
                $name = TelegramService::escapeMarkdown($name);
            }

            $cast[] = [
                'name' => $name,
                'hero' => $heroName,
                'deaths' => (int) ($player['deaths'] ?? 0),
                'hero_damage' => (int) ($player['hero_damage'] ?? 0),
                'hero_healing' => (int) ($player['hero_healing'] ?? 0),
                'slot' => (int) ($player['player_slot'] ?? 0),
                'winner' => $player['custom_game']['winner'] ?? null,
            ];
        }

        usort($cast, fn (array $a, array $b) => $a['slot'] <=> $b['slot']);

        return $cast;
    }

    /**
     * Members' custom_game.winner, falling back to DotaMatch::outcome.
     */
    private function membersWon(DotaMatch $match, array $cast): bool
    {
        foreach ($cast as $row) {
            if (is_bool($row['winner'])) {
                return $row['winner'];
            }
        }

        return $match->outcome === 'Won';
    }

    private function resultLine(bool $won, int $minutes, array $cast): string
    {
        $totalDeaths = array_sum(array_column($cast, 'deaths'));

        $pool = match (true) {
            $won && $totalDeaths === 0 => 'no_deaths',
            ! $won && $minutes < 10 => 'short_loss',
            $minutes > 45 => 'long',
            default => $won ? 'win' : 'lose',
        };

        return str_replace('{m}', (string) $minutes, $this->pick($pool));
    }

    /**
     * Award line for the member with the highest value (first in cast order on ties),
     * or null when no member has a value above zero.
     */
    private function award(array $cast, string $stat, string $emoji, string $titlePool, callable $describe): ?string
    {
        $best = null;

        foreach ($cast as $row) {
            if ($row[$stat] > 0 && ($best === null || $row[$stat] > $best[$stat])) {
                $best = $row;
            }
        }

        if ($best === null) {
            return null;
        }

        return "{$emoji} **".$this->pick($titlePool)."** — {$best['hero']} (".$describe($best[$stat]).')';
    }

    private function pick(string $pool): string
    {
        return ($this->picker)(self::POOLS[$pool]);
    }
}
