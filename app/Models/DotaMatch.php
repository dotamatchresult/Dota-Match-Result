<?php

namespace App\Models;

use App\Enums\GameMode;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class DotaMatch extends Model
{
    /** @use HasFactory<\Database\Factories\DotaMatchFactory> */
    use HasFactory;

    protected $fillable = [
        'match_id',
        'match_timestamp',
        'finished_at',
        'match_data',
        'members',
        'data_source',
        'notified_at',
        'resend_count',
        'last_resent_at',
        'parse_status',
        'parse_job_id',
        'parse_requested_at',
        'parse_completed_at',
        'parse_retry_count',
        'ai_analysis',
        'analysis_data',
        'ai_analyzed_at',
    ];

    protected function casts(): array
    {
        return [
            'match_data' => 'array',
            'members' => 'array',
            'analysis_data' => 'array',
            'match_timestamp' => 'datetime',
            'finished_at' => 'datetime',
            'notified_at' => 'datetime',
            'last_resent_at' => 'datetime',
            'parse_requested_at' => 'datetime',
            'parse_completed_at' => 'datetime',
            'ai_analyzed_at' => 'datetime',
        ];
    }

    public function memberModels(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'members');
    }

    protected function team(): Attribute
    {
        return Attribute::make(
            get: function () {
                $matchData = $this->match_data;
                $memberIds = $this->members;

                if (empty($matchData['players']) || empty($memberIds)) {
                    return 'Unknown';
                }

                $members = Member::whereIn('id', $memberIds)->get()->keyBy('steam_id');

                foreach ($matchData['players'] as $player) {
                    $accountId = $player['account_id'] ?? null;

                    if (! $accountId) {
                        continue;
                    }

                    $steamId = Member::convertAccountIdToSteamId($accountId);

                    if ($members->has($steamId)) {
                        $playerSlot = $player['player_slot'] ?? 0;
                        $isRadiant = $playerSlot < 128;

                        return $isRadiant ? 'Radiant' : 'Dire';
                    }
                }

                return 'Unknown';
            }
        );
    }

    protected function outcome(): Attribute
    {
        return Attribute::make(
            get: function () {
                $matchData = $this->match_data;
                $memberIds = $this->members;

                return static::matchOutcome($matchData, $memberIds);
            }
        );
    }

    /**
     * Get computed metrics from analysis pipeline
     */
    public function getComputedMetrics(): ?array
    {
        return $this->analysis_data;
    }

    /**
     * Check if match has been analyzed by the pipeline
     */
    public function hasAnalysis(): bool
    {
        return ! empty($this->ai_analysis) && ! empty($this->analysis_data);
    }

    /**
     * General (PvP) match: whitelisted game mode in a public/ranked lobby. Non-general
     * matches (events, custom lobbies, ...) are kept out of stats, challenges and parsing.
     */
    public function isGeneralMatch(): bool
    {
        $matchData = $this->match_data ?? [];

        return GameMode::isGeneral(
            isset($matchData['game_mode']) ? (int) $matchData['game_mode'] : null,
            isset($matchData['lobby_type']) ? (int) $matchData['lobby_type'] : null,
        );
    }

    /**
     * Midway of Madness event match (game_mode 19, Cosmic Chaos event).
     */
    public function isMidwayOfMadness(): bool
    {
        return (int) ($this->match_data['game_mode'] ?? -1) === GameMode::Event->value;
    }

    /**
     * Determine if the outcome was a win. For custom/event games the first member's
     * custom_game.winner decides; otherwise the member's side against radiant_win.
     */
    public static function matchOutcome(array $matchData, array $memberIds): string
    {
        if (empty($matchData['players']) || empty($memberIds)) {
            return 'Unknown';
        }

        $radiantWin = $matchData['radiant_win'] ?? false;
        $members = Member::whereIn('id', $memberIds)->get()->keyBy('steam_id');

        foreach ($matchData['players'] as $player) {
            $accountId = $player['account_id'] ?? null;

            if (! $accountId) {
                continue;
            }

            $steamId = Member::convertAccountIdToSteamId($accountId);

            if ($members->has($steamId)) {
                $customWinner = $player['custom_game']['winner'] ?? null;

                if (is_bool($customWinner)) {
                    return $customWinner ? 'Won' : 'Lost';
                }

                $playerSlot = $player['player_slot'] ?? 0;
                $isRadiant = $playerSlot < 128;

                return ($isRadiant === $radiantWin) ? 'Won' : 'Lost';
            }
        }

        return 'Unknown';
    }
}
