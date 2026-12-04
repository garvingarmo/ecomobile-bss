<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The same plan at another price in one state, for a period. */
class PlanStatePrice extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['plan_id', 'state', 'price_cents', 'activation_fee_cents', 'sim_fee_cents', 'effective_from',
        'effective_to', 'set_by'];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'effective_to' => 'datetime'];
    }
}
