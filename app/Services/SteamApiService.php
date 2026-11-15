<?php

namespace App\Services;

use App\Models\Member;
use App\Services\OpenDota\OpenDotaClient;
use App\Support\SafeLog;
use Illuminate\Support\Facades\Http;

/**
 * Steam Web API. Used for Discovery (GetMatchHistory) and news only;
 * Match details always come from OpenDota.
 */
class SteamApiService
{
    private string $apiKey;

    private string $baseUrl = 'https://api.steampowered.com';

    public function __construct()
    {
        $this->apiKey = (string) config('services.steam.api_key');
    }

    /**
     * Get match history for a player (Discovery).
     *
     * @param  string|null  $startAtMatchId  Page backwards from this match id (inclusive)
     */
    public function getMatchHistory(string $steamId, int $limit = 10, ?string $startAtMatchId = null): ?array
    {
        $response = null;
        $error = null;

        try {
            $query = [
                'key' => $this->apiKey,
                'account_id' => Member::convertSteamIdToAccountId($steamId),
                'matches_requested' => $limit,
            ];

            if ($startAtMatchId !== null) {
                $query['start_at_match_id'] = $startAtMatchId;
            }

            /** @var \Illuminate\Http\Client\Response $response */
            $response = Http::timeout(60)
                ->get("{$this->baseUrl}/IDOTA2Match_570/GetMatchHistory/v1/", $query);

            if ($response->successful()) {
                return $response->json('result.matches');
            }
        } catch (\Throwable $e) {
            $error = SafeLog::sanitize($e->getMessage());
        }

        if ($error !== null) {
            SafeLog::error('Steam API GetMatchHistory exception', [
                'steam_id' => $steamId,
                'error' => $error,
            ]);
        } else {
            SafeLog::error('Steam API GetMatchHistory failed', [
                'steam_id' => $steamId,
                'status' => $response?->status(),
                'body' => SafeLog::sanitize($response?->body()),
            ]);
        }

        return null;
    }

    /**
     * Get Match details from OpenDota /api/matches/{id}, through the quota-aware client.
     *
     * Returns null on any failure (404, quota, breaker open). Callers that need to
     * know why should use OpenDotaClient::matchDetails() directly.
     */
    public function getMatchDetails(string $matchId): ?array
    {
        $result = app(OpenDotaClient::class)->matchDetails($matchId);

        return $result->ok() && is_array($result->data) ? $result->data : null;
    }

    /**
     * Get latest DotA 2 news from Steam
     */
    public function getLatestNews(int $count = 10): ?array
    {
        $response = null;
        $error = null;

        try {
            /** @var \Illuminate\Http\Client\Response $response */
            $response = Http::timeout(60)
                ->get("{$this->baseUrl}/ISteamNews/GetNewsForApp/v0002/", [
                    'appid' => 570,
                    'count' => $count,
                    'format' => 'json',
                ]);

            if ($response->successful()) {
                $newsItems = $response->json('appnews.newsitems', []);

                // Filter to only official DotA 2 announcements
                return collect($newsItems)
                    ->filter(fn ($item) => ($item['feedname'] ?? '') === 'steam_community_announcements')
                    ->values()
                    ->toArray();
            }
        } catch (\Throwable $e) {
            $error = SafeLog::sanitize($e->getMessage());
        }

        if ($error !== null) {
            SafeLog::error('Steam API GetLatestNews exception', ['error' => $error]);
        } else {
            SafeLog::error('Steam API GetLatestNews failed', [
                'status' => $response?->status(),
                'body' => SafeLog::sanitize($response?->body()),
            ]);
        }

        return null;
    }
}
