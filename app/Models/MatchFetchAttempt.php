<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-match memory of failed Match details fetches from OpenDota.
 *
 * Only matches that OpenDota has not returned yet live here (usually because of
 * Ingest lag). The row is deleted once the match is stored in dota_matches.
 */
class MatchFetchAttempt extends Model
{
    public const STATE_PENDING = 'pending';

    public const STATE_GAVE_UP = 'gave_up';

    protected $fillable = [
        'match_id',
        'match_seq_num',
        'attempts',
        'next_attempt_at',
        'state',
        'last_status',
        'last_error',
        'nudged_at',
    ];

    protected function casts(): array
    {
        return [
            'match_seq_num' => 'integer',
            'attempts' => 'integer',
            'last_status' => 'integer',
            'next_attempt_at' => 'datetime',
            'nudged_at' => 'datetime',
        ];
    }

    public function isDue(): bool
    {
        return $this->state === self::STATE_PENDING
            && ($this->next_attempt_at === null || $this->next_attempt_at->lte(now()));
    }
}
