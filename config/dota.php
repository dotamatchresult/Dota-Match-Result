<?php

return [
    'message_enabled' => env('APP_ENV') === 'production',

    // Number of recent matches to check per player
    'match_to_check' => 15,

    // Seconds to wait between Steam GetMatchHistory calls during Discovery
    'discovery_sleep_seconds' => (int) env('DOTA_DISCOVERY_SLEEP_SECONDS', 1),

    /*
    | Match details always come from OpenDota. Every OpenDota call goes through
    | App\Services\OpenDota\OpenDotaClient, which tracks the free-tier quota in
    | the provider_circuits table and stops calling when it is exhausted.
    */
    'opendota' => [
        // Wait this long after a known match end before the first Match details request
        'first_attempt_delay_minutes' => (int) env('DOTA_OPENDOTA_FIRST_ATTEMPT_DELAY', 3),

        // 404 retry ladder (minutes) for one match, then hourly until give_up_after_hours
        'retry_ladder_minutes' => [1, 2, 3, 5, 10, 15, 30],
        'retry_hourly_minutes' => 60,
        'give_up_after_hours' => (int) env('DOTA_OPENDOTA_GIVE_UP_HOURS', 24),

        // Short backoff after a 5xx / timeout for one match
        'server_error_retry_minutes' => 1,

        // New parse requests (/api/request, cost ~10) only when at least this much daily quota is left
        'parse_min_remaining_day' => (int) env('DOTA_OPENDOTA_PARSE_MIN_REMAINING', 500),

        // Circuit breaker
        'daily_reset_timezone' => env('DOTA_OPENDOTA_DAILY_RESET_TZ', 'UTC'),
        'minute_open_seconds' => 60,
        'failure_threshold' => 3,
        'failure_open_minutes' => 5,

        // After a match has been 404 for nudge_after_minutes, call /api/request/{id} once.
        // Off until verified that it makes OpenDota store the match (decision Q9).
        'nudge_enabled' => (bool) env('DOTA_OPENDOTA_NUDGE', false),
        'nudge_after_minutes' => 30,
    ],

    'late_notification' => [
        // matches:check labels a match as a Late notification when it ended more than this long ago
        'after_minutes' => (int) env('DOTA_LATE_NOTIFICATION_AFTER_MINUTES', 60),
    ],

    'backfill' => [
        // Backfilled matches that ended within this window get a Late notification; older ones are silent
        'notify_within_hours' => 24,
        'page_size' => 100,
        'max_pages' => 20,
    ],

    'weekly_summary' => [
        'enabled' => true,
        'day_of_week' => '1', // 1=Monday, 2=Tuesday, ..., 7=Sunday
        'time' => '10:00',
    ],

    'github' => [
        'min_files' => 100, // Minimum files changed to trigger a notification
    ],

    'image_preview' => env('IMAGE_PREVIEW_URL', 'https://image-preview-delta.vercel.app/api/preview'),

    'daily_challenge' => [
        'enabled' => env('DAILY_CHALLENGE_ENABLED', true),
        'max_active_per_destination' => 5,
        'assignment_time' => '08:00',
        'announcement_time' => '08:00',
        'review_time' => '23:00',
        'timezone' => 'Asia/Jakarta',
        'assignment_history_days' => 14,
        'review_force_after_hours' => 12,
        'evaluators' => [
            // Existing
            'total_kills' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            'total_denies' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            'total_heal' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            'hero_win' => \App\Services\ChallengeEvaluators\HeroWinEvaluator::class,
            'item_win' => \App\Services\ChallengeEvaluators\ItemWinEvaluator::class,
            'last_hits' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            'zero_death_win' => \App\Services\ChallengeEvaluators\ZeroDeathWinEvaluator::class,
            'fast_win' => \App\Services\ChallengeEvaluators\FastWinEvaluator::class,
            // Accumulative Team (new)
            'total_assists' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            'total_hero_damage' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            'total_tower_damage' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            'total_last_hits' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            'total_net_worth' => \App\Services\ChallengeEvaluators\AccumulativeTeamMetricEvaluator::class,
            // Single Match Team (new)
            'team_assists_match' => \App\Services\ChallengeEvaluators\SingleMatchTeamMetricEvaluator::class,
            'team_kills_match' => \App\Services\ChallengeEvaluators\SingleMatchTeamMetricEvaluator::class,
            'team_last_hits_match' => \App\Services\ChallengeEvaluators\SingleMatchTeamMetricEvaluator::class,
            'team_denies_match' => \App\Services\ChallengeEvaluators\SingleMatchTeamMetricEvaluator::class,
            'team_hero_damage_match' => \App\Services\ChallengeEvaluators\SingleMatchTeamMetricEvaluator::class,
            'team_tower_damage_match' => \App\Services\ChallengeEvaluators\SingleMatchTeamMetricEvaluator::class,
            // Single Match Individual (new)
            'player_kills_match' => \App\Services\ChallengeEvaluators\SingleMatchIndividualMetricEvaluator::class,
            'player_assists_match' => \App\Services\ChallengeEvaluators\SingleMatchIndividualMetricEvaluator::class,
            'player_last_hits_match' => \App\Services\ChallengeEvaluators\SingleMatchIndividualMetricEvaluator::class,
            'player_hero_damage_match' => \App\Services\ChallengeEvaluators\SingleMatchIndividualMetricEvaluator::class,
            'player_tower_damage_match' => \App\Services\ChallengeEvaluators\SingleMatchIndividualMetricEvaluator::class,
            'player_net_worth_match' => \App\Services\ChallengeEvaluators\SingleMatchIndividualMetricEvaluator::class,
            'player_gpm_match' => \App\Services\ChallengeEvaluators\SingleMatchIndividualMetricEvaluator::class,
            'player_xpm_match' => \App\Services\ChallengeEvaluators\SingleMatchIndividualMetricEvaluator::class,
        ],
    ],
];
