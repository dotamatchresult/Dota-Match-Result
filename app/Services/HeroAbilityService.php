<?php

namespace App\Services;

use App\Models\HeroAbility;
use App\Models\HeroFacet;
use App\Services\OpenDota\OpenDotaClient;
use App\Support\SafeLog;

class HeroAbilityService
{
    /**
     * Get all ability names for a given hero NPC name
     *
     * @return array<int, string>
     */
    public function getAbilitiesForHero(string $heroNpcName): array
    {
        return HeroAbility::where('hero_npc_name', $heroNpcName)
            ->pluck('name')
            ->all();
    }

    /**
     * Get all facets for a given hero NPC name
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, HeroFacet>
     */
    public function getFacetsForHero(string $heroNpcName)
    {
        return HeroFacet::where('hero_npc_name', $heroNpcName)->get();
    }

    /**
     * Sync hero abilities (skills) and facets from OpenDota API
     */
    public function sync(): bool
    {
        $result = app(OpenDotaClient::class)->get('/api/constants/hero_abilities');

        if (! $result->ok()) {
            SafeLog::error('Failed to fetch hero abilities from OpenDota API', [
                'outcome' => $result->outcome,
                'status' => $result->status,
            ]);

            return false;
        }

        $heroes = $result->data;

        if (empty($heroes) || ! is_array($heroes)) {
            SafeLog::error('No hero ability data returned from OpenDota API');

            return false;
        }

        $abilityCount = 0;
        $facetCount = 0;
        $error = null;

        try {
            foreach ($heroes as $heroNpcName => $data) {
                foreach ($data['abilities'] ?? [] as $abilityName) {
                    HeroAbility::updateOrCreate(
                        ['name' => $abilityName],
                        ['hero_npc_name' => $heroNpcName]
                    );
                    $abilityCount++;
                }

                foreach ($data['facets'] ?? [] as $facet) {
                    HeroFacet::updateOrCreate(
                        ['name' => $facet['name']],
                        [
                            'hero_npc_name' => $heroNpcName,
                            'title' => $facet['title'] ?? $facet['name'],
                            'icon' => $facet['icon'] ?? null,
                            'color' => $facet['color'] ?? null,
                        ]
                    );
                    $facetCount++;
                }
            }

        } catch (\Throwable $e) {
            $error = SafeLog::sanitize($e->getMessage());
        }

        if ($error !== null) {
            SafeLog::error('Failed to sync hero abilities', ['error' => $error]);

            return false;
        }

        SafeLog::info('Hero abilities and facets synced successfully', [
            'heroes' => count($heroes),
            'abilities' => $abilityCount,
            'facets' => $facetCount,
        ]);

        return true;
    }
}
