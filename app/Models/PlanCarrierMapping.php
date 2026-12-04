<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How a plan is delivered on one carrier: the carrier's plan, billing code, features, eSIM route, dates. */
class PlanCarrierMapping extends Model
{
    public const PUBLISH = ['not_published', 'published', 'failed', 'manual'];

    protected $fillable = ['plan_id', 'carrier_id', 'carrier_plan_id', 'billing_code', 'features', 'esim_route',
        'effective_from', 'effective_to', 'publish_status', 'notes'];

    protected function casts(): array
    {
        return ['features' => 'array', 'esim_route' => 'boolean', 'effective_from' => 'datetime', 'effective_to' => 'datetime'];
    }

    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    public function carrierPlan(): BelongsTo
    {
        return $this->belongsTo(CarrierPlan::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
