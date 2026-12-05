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
            'Lolos juga akhirnya.',
            'Tumben bener mainnya.',
            'Menang sih, tapi besok tetap kerja.',
            'Keluar pasar malam dengan selamat.',
            'Bisa tidur tenang malem ini.',
            'Nggak jadi beban semua hari ini.',
            'Menang tipis, yang penting kelar.',
            'Lumayan, nggak sia-sia begadang.',
            'Kok iso menang padahal mainnya gitu.',
            'Cukup buat nutup malem ini.',
            'Menang, tapi nggak usah sombong dulu.',
            'Selamat sampai pintu keluar wahana.',
        ],
        'lose' => [
            'Buang-buang waktu aja.',
            'Udah malem malah kalah.',
            'Nggak kaget sih kalau kalah.',
            'Udah dibilangin jangan maksa.',
            'Sia-sia begadang kalau ujungnya gini.',
            'Mending tidur dari tadi.',
            'Tiket hangus, pulang tangan kosong.',
            'Rata lagi, wes biasa.',
            'Salah siapa coba kalau gini.',
            'Nggak ada yang beres mainnya.',
            'Susah emang kalau skill pas-pasan.',
            'Udah tua, refleks mulai lambat.',
        ],
        'no_deaths' => [
            'Nggak ada yang mati, tumben.',
            'Bersih tanpa nyawa melayang.',
            'Main aman semua, takut mati ya.',
            'Nggak ada yang feed, tumben waras.',
            'Kompak nggak ngasih nyawa gratisan.',
            'Utuh semua sampai akhir.',
            'Tumben nggak ada yang jadi beban.',
        ],
        'short_loss' => [
            'Cuma {m} menit, ngapain aja tadi.',
            'Baru {m} menit udah bubar.',
            '{m} menit doang, lebih lama nyari match.',
            'Nggak sampai sepuluh menit, cuma {m} menit.',
            '{m} menit langsung pulang, cepet banget.',
        ],
        'long' => [
            '{m} menit, udah kayak lembur kantor.',
            'Nyangkut {m} menit di satu game.',
            'Awet bener sampai {m} menit.',
            'Udah {m} menit, pinggang aman.',
            '{m} menit main ginian doang.',
        ],
        'cast_heading' => ['Daftar Beban', 'Badut Jowo', 'Badut Pasar Malam', 'Tim Hore', 'Warga Lobi', 'Pemain Wahana'],
        'award_deaths' => ['Langganan Kuburan', 'Hobi Mati', 'ATM Berjalan', 'Tukang Feed', 'Target Utama', 'Setor Nyawa', 'Duta Respawn'],
        'award_healing' => ['BPJS Keliling', 'Tukang Tambal', 'Dokter Jaga', 'Paling Peduli', 'Penjaga Nyawa'],
        'award_damage' => ['Paling Galak', 'Tukang Gebuk', 'Kerja Sendiri', 'Tulang Punggung', 'Carry Beneran', 'Tukang Pukul'],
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

        // OpenDota often reports hero_damage as 0 for every player in this mostly-PvE mode,
        // so a stat column is shown only when some member has a value for it.
        $showDamage = max(array_column($cast, 'hero_damage')) > 0;
        $showHealing = max(array_column($cast, 'hero_healing')) > 0;

        $message .= '🎟️ **'.$this->pick('cast_heading')."**\n";
        foreach ($cast as $row) {
            $stats = ["☠️ {$row['deaths']}"];

            if ($showDamage) {
                $stats[] = '⚔️ '.self::formatNumber($row['hero_damage']);
            }

            if ($showHealing) {
                $stats[] = '💉 '.self::formatNumber($row['hero_healing']);
            }

            $message .= "- **{$row['name']}** ({$row['hero']}) — ".implode(' · ', $stats)."\n";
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
            $minutes > 60 => 'long',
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
