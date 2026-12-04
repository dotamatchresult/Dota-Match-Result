<?php

namespace App\Enums;

/**
 * Dota 2 game_mode ids (as reported by OpenDota) and which of them count as a
 * general (PvP) match for stats, challenges and parsing.
 */
enum GameMode: int
{
    case Unknown = 0;
    case AllPick = 1;
    case CaptainsMode = 2;
    case RandomDraft = 3;
    case SingleDraft = 4;
    case AllRandom = 5;
    case Intro = 6;
    case Diretide = 7;
    case ReverseCaptainsMode = 8;
    case Greeviling = 9;
    case Tutorial = 10;
    case MidOnly = 11;
    case LeastPlayed = 12;
    case NewPlayerPool = 13;
    case CompendiumMatchmaking = 14;
    case Custom = 15;
    case CaptainsDraft = 16;
    case BalancedDraft = 17;
    case AbilityDraft = 18;
    case Event = 19;
    case AllRandomDeathMatch = 20;
    case OneVsOneMid = 21;
    case RankedAllPick = 22;
    case Turbo = 23;

    /** lobby_type values that count as general: 0 public matchmaking, 7 ranked. */
    public const GENERAL_LOBBY_TYPES = [0, 7];

    public function label(): string
    {
        return match ($this) {
            self::Unknown => 'Unknown',
            self::AllPick => 'All Pick',
            self::CaptainsMode => 'Captains Mode',
            self::RandomDraft => 'Random Draft',
            self::SingleDraft => 'Single Draft',
            self::AllRandom => 'All Random',
            self::Intro => 'Intro',
            self::Diretide => 'The Diretide',
            self::ReverseCaptainsMode => 'Reverse Captains Mode',
            self::Greeviling => 'The Greeviling',
            self::Tutorial => 'Tutorial',
            self::MidOnly => 'Mid Only',
            self::LeastPlayed => 'Least Played',
            self::NewPlayerPool => 'New Player Pool',
            self::CompendiumMatchmaking => 'Compendium Matchmaking',
            self::Custom => 'Custom',
            self::CaptainsDraft => 'Captains Draft',
            self::BalancedDraft => 'Balanced Draft',
            self::AbilityDraft => 'Ability Draft',
            self::Event => 'Event',
            self::AllRandomDeathMatch => 'All Random Death Match',
            self::OneVsOneMid => '1v1 Mid',
            self::RankedAllPick => 'All Pick Ranked',
            self::Turbo => 'Turbo',
        };
    }

    /** Whether this game mode is on the general (PvP) whitelist. */
    public function isGeneralMode(): bool
    {
        return in_array($this, [
            self::AllPick,
            self::CaptainsMode,
            self::RandomDraft,
            self::SingleDraft,
            self::AllRandom,
            self::CaptainsDraft,
            self::AbilityDraft,
            self::RankedAllPick,
            self::Turbo,
        ], true);
    }

    /** Display name for a game_mode id; 'Unknown' for null or unmapped ids. */
    public static function nameFor(?int $gameMode): string
    {
        return self::tryFrom($gameMode ?? 0)?->label() ?? self::Unknown->label();
    }

    /**
     * A match is general when its game mode is whitelisted and, if lobby_type is known,
     * it was played in a public or ranked lobby. A null lobby_type (matches stored before
     * lobby_type was kept) is not checked.
     */
    public static function isGeneral(?int $gameMode, ?int $lobbyType): bool
    {
        if ($gameMode === null || ! (self::tryFrom($gameMode)?->isGeneralMode() ?? false)) {
            return false;
        }

        return $lobbyType === null || in_array($lobbyType, self::GENERAL_LOBBY_TYPES, true);
    }
}
