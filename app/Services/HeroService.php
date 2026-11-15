<?php

namespace App\Services;

use App\Models\Hero;
use App\Services\OpenDota\OpenDotaClient;
use App\Support\SafeLog;

class HeroService
{
    /**
     * Get hero name by hero ID
     */
    public function getHeroName(int $heroId): string
    {
        $hero = Hero::where('hero_id', $heroId)->first();

        if ($hero) {
            return $hero->localized_name;
        }

        SafeLog::warning('Unknown hero ID', ['hero_id' => $heroId]);

        return "Hero #{$heroId}";
    }

    /**
     * Sync heroes from OpenDota API
     */
    public function syncHeroes(): bool
    {
        $result = app(OpenDotaClient::class)->get('/api/heroes');

        if (! $result->ok()) {
            SafeLog::error('Failed to fetch heroes from OpenDota API', [
                'outcome' => $result->outcome,
                'status' => $result->status,
            ]);

            return false;
        }

        $heroes = $result->data;

        if (empty($heroes) || ! is_array($heroes)) {
            SafeLog::error('No heroes returned from OpenDota API');

            return false;
        }

        $error = null;

        try {
            foreach ($heroes as $hero) {
                Hero::updateOrCreate(
                    ['hero_id' => $hero['id']],
                    [
                        'name' => $hero['name'],
                        'localized_name' => $hero['localized_name'],
                    ]
                );
            }

        } catch (\Throwable $e) {
            $error = SafeLog::sanitize($e->getMessage());
        }

        if ($error !== null) {
            SafeLog::error('Failed to sync heroes', ['error' => $error]);

            return false;
        }

        SafeLog::info('Heroes synced successfully', ['count' => count($heroes)]);

        return true;
    }
}
