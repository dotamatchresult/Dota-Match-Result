<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Quota and circuit-breaker state for one external provider (e.g. 'opendota').
 */
class ProviderCircuit extends Model
{
    public const STATE_CLOSED = 'closed';

    public const STATE_OPEN = 'open';

    protected $fillable = [
        'provider',
        'remaining_day',
        'remaining_minute',
        'quota_observed_at',
        'state',
        'open_until',
        'open_reason',
        'consecutive_failures',
        'last_status',
    ];

    protected function casts(): array
    {
        return [
            'remaining_day' => 'integer',
            'remaining_minute' => 'integer',
            'consecutive_failures' => 'integer',
            'last_status' => 'integer',
            'quota_observed_at' => 'datetime',
            'open_until' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->state === self::STATE_OPEN
            && $this->open_until !== null
            && $this->open_until->isFuture();
    }
}
