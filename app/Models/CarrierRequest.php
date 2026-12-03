<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One request to a carrier, stored before it is sent (docs/carrier-structure.md 2.12). Waits while the carrier is
 * paused or down, goes in order per sequence_key, is never resent blindly when its outcome is unclear.
 */
class CarrierRequest extends Model
{
    public const OPEN = ['waiting', 'sending'];

    public const FINAL = ['done', 'refused', 'unclear', 'expired', 'cancelled'];

    protected $fillable = ['uuid', 'carrier', 'function', 'payload', 'sequence_key', 'order_ref', 'status', 'attempts',
        'not_before', 'expires_at', 'wait_reason', 'result', 'transaction_id', 'created_by', 'resolved_by', 'done_at'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'result' => 'array',
            'not_before' => 'datetime',
            'expires_at' => 'datetime',
            'done_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
