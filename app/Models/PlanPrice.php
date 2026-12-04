<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A plan price row. Never edited once started: a change ends it and starts a new row (owner, Dec 3 2026). */
class PlanPrice extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['plan_id', 'price_cents', 'activation_fee_cents', 'sim_fee_cents', 'first_line_cents',
        'extra_line_cents', 'effective_from', 'effective_to', 'existing_lines', 'set_by', 'reason'];

    protected function casts(): array
    {
        return ['effective_from' => 'datetime', 'effective_to' => 'datetime'];
    }
}
