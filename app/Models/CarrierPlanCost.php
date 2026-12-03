<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CarrierPlanCost extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['carrier_plan_id', 'monthly_cents', 'effective_from', 'effective_to', 'set_by', 'note'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'effective_to' => 'date'];
    }
}
