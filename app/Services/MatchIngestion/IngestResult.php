<?php

namespace App\Services\MatchIngestion;

use App\Models\DotaMatch;
use Illuminate\Support\Collection;

final class IngestResult
{
    /** Row inserted by this call: the caller may notify. */
    public const INSERTED = 'inserted';

    /** Another process inserted the row first: do not notify. */
    public const DUPLICATE = 'duplicate';

    /** next_attempt_at not reached yet; no request sent. */
    public const WAITING = 'waiting';

    /** OpenDota returned 404 (Ingest lag); retry later on the ladder. */
    public const NOT_FOUND = 'not_found';

    /** Other failure (5xx, timeout, bad payload); retry later. */
    public const FAILED = 'failed';

    /** Retry window exhausted; the match is no longer fetched. */
    public const GAVE_UP = 'gave_up';

    /** OpenDota quota exhausted / circuit open: stop processing this run. */
    public const STOPPED = 'stopped';

    public function __construct(
        public readonly string $status,
        public readonly ?DotaMatch $match = null,
        public readonly ?Collection $members = null,
        public readonly ?string $outcome = null,
    ) {}
}
