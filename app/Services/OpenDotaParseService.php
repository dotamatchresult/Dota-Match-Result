<?php

namespace App\Services;

use App\Services\OpenDota\OpenDotaClient;

/**
 * OpenDota Parse requests. All calls go through OpenDotaClient (quota + breaker).
 */
class OpenDotaParseService
{
    public function __construct(
        protected OpenDotaClient $client,
    ) {}

    /**
     * Request OpenDota to parse a match (costs ~10 calls of the daily quota).
     *
     * Returns null on failure, including when the request was not sent because
     * the quota is too low or the circuit is open; check canRequestParse() /
     * the client first to tell a deferral from a failure.
     */
    public function requestParse(string $matchId): ?array
    {
        if (! $this->client->canRequestParse()) {
            return null;
        }

        $result = $this->client->post("/api/request/{$matchId}");

        return $result->ok() && is_array($result->data) ? $result->data : null;
    }

    /**
     * Whether a new Parse request may be sent now (circuit closed and enough daily quota left).
     */
    public function canRequestParse(): bool
    {
        return $this->client->canRequestParse();
    }

    /**
     * Whether OpenDota can be called at all right now.
     */
    public function isAvailable(): bool
    {
        return $this->client->isAvailable();
    }

    /**
     * Check parse job status.
     * Returns null when parsing is complete (OpenDota answers `null` for a finished job)
     * and also on failure; callers check isAvailable() afterwards to tell a quota stop apart.
     */
    public function checkParseStatus(string $jobId): mixed
    {
        $result = $this->client->get("/api/request/{$jobId}");

        return $result->ok() ? $result->data : null;
    }
}
