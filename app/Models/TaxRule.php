<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A manual tax rule, used only when the tax service cannot answer (owner, Dec 4 2026). */
class TaxRule extends Model
{
    public const LEVELS = ['federal', 'state', 'local'];
    public const CHARGED_ON = ['plan_price' => 'Plan price', 'activation_fee' => 'Activation fee', 'all' => 'Everything charged'];

    protected $fillable = ['name', 'level', 'states', 'rate_ppm', 'amount_cents', 'charged_on', 'plan_ids',
        'effective_from', 'effective_to', 'active'];

    protected function casts(): array
    {
        return ['states' => 'array', 'plan_ids' => 'array', 'effective_from' => 'datetime', 'effective_to' => 'datetime', 'active' => 'boolean'];
    }
}
