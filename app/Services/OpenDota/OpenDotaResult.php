<?php

namespace App\Services\OpenDota;

/**
 * Outcome of one OpenDota call made through OpenDotaClient.
 */
final class OpenDotaResult
{
    public const OK = 'ok';

    public const NOT_FOUND = 'not_found';

    public const RATE_LIMITED = 'rate_limited';

    public const SERVER_ERROR = 'server_error';

    public const CLIENT_ERROR = 'client_error';

    /** No request was sent because the circuit is open. */
    public const BLOCKED = 'blocked';

    public function __construct(
        public readonly string $outcome,
        public readonly ?int $status = null,
        public readonly mixed $data = null,
        public readonly ?string $error = null,
    ) {}

    public function ok(): bool
    {
        return $this->outcome === self::OK;
    }

    public function isNotFound(): bool
    {
        return $this->outcome === self::NOT_FOUND;
    }

    /**
     * True when OpenDota is unavailable for quota/breaker reasons, so callers
     * should stop and try again later rather than count this as a failure.
     */
    public function isUnavailable(): bool
    {
        return in_array($this->outcome, [self::BLOCKED, self::RATE_LIMITED], true);
    }
}
