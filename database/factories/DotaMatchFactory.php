<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\DotaMatch>
 */
class DotaMatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $memberId = fake()->numberBetween(1, 10);
        $accountId = 52079950 + $memberId;

        return [
            'match_id' => fake()->unique()->numerify('########'),
            'match_data' => [
                'radiant_win' => fake()->boolean(),
                // General (PvP) modes only; use a state for event/custom matches.
                'game_mode' => fake()->randomElement([1, 2, 3, 4, 5, 16, 18, 22, 23]),
                'duration' => fake()->numberBetween(1200, 3600),
                'radiant_score' => fake()->numberBetween(10, 50),
                'dire_score' => fake()->numberBetween(10, 50),
                'players' => [
                    [
                        'account_id' => $accountId,
                        'player_slot' => 0,
                        'hero_id' => fake()->numberBetween(1, 150),
                        'kills' => fake()->numberBetween(0, 20),
                        'deaths' => fake()->numberBetween(0, 20),
                        'assists' => fake()->numberBetween(0, 30),
                    ],
                ],
            ],
            'members' => [
                $memberId,
            ],
            'notified_at' => null,
        ];
    }

    /**
     * Midway of Madness (Cosmic Chaos event) match, shaped like OpenDota match 9116112145:
     * game_mode 19, lobby_type 12, 4 players all on Radiant (slots 0-3), no kills,
     * per-player custom_game {team, winner}. The first player is the factory's member.
     */
    public function midwayOfMadness(bool $won = true): static
    {
        return $this->state(function (array $attributes) use ($won) {
            $accountId = $attributes['match_data']['players'][0]['account_id'] ?? 52079951;

            return [
                'match_data' => [
                    'radiant_win' => false,
                    'game_mode' => 19,
                    'lobby_type' => 12,
                    'duration' => 2400,
                    'radiant_score' => 0,
                    'dire_score' => 17,
                    'first_blood_time' => 0,
                    'players' => array_map(fn (int $slot) => [
                        'account_id' => $slot === 0 ? $accountId : null,
                        'player_slot' => $slot,
                        'hero_id' => fake()->numberBetween(1, 150),
                        'kills' => 0,
                        'deaths' => fake()->numberBetween(0, 8),
                        'assists' => 0,
                        'hero_damage' => fake()->numberBetween(2000, 15000),
                        'hero_healing' => fake()->numberBetween(0, 6000),
                        'custom_game' => ['team' => 2, 'winner' => $won],
                    ], [0, 1, 2, 3]),
                ],
            ];
        });
    }
}
