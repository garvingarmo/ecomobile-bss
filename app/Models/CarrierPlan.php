<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One plan in a carrier's own catalog (PWG plan ID, 321 plan_soc, …). New plans start "unconfirmed". */
class CarrierPlan extends Model
{
    public const STATUSES = ['unconfirmed', 'live', 'retired'];

    protected $fillable = ['carrier_id', 'code', 'name', 'status', 'billing_code_id', 'data_mb', 'high_speed_mb', 'hotspot_mb', 'talk_minutes',
        'texts', 'unlimited_talk', 'unlimited_text', 'unlimited_data', 'international', 'validity_days',
        'carrier_enforces_expiry', 'esim_allowed', 'byod_allowed', 'pool_capable', 'balances_at_renewal', 'area_limits',
        'raw', 'notes'];

    protected function casts(): array
    {
        return [
            'unlimited_talk' => 'boolean', 'unlimited_text' => 'boolean', 'unlimited_data' => 'boolean',
            'international' => 'boolean', 'carrier_enforces_expiry' => 'boolean', 'esim_allowed' => 'boolean',
            'byod_allowed' => 'boolean', 'pool_capable' => 'boolean', 'raw' => 'array',
        ];
    }

    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    /** The billing code this plan's lines are activated on (PWG). */
    public function billingCode(): BelongsTo
    {
        return $this->belongsTo(CarrierBillingCode::class, 'billing_code_id');
    }

    public function costs(): HasMany
    {
        return $this->hasMany(CarrierPlanCost::class)->orderByDesc('effective_from')->orderByDesc('id');
    }

    /** Monthly wholesale cost in cents on a date (history kept), or null. */
    public function costOn(?string $date = null): ?int
    {
        $date ??= now()->toDateString();

        return $this->hasMany(CarrierPlanCost::class)
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->value('monthly_cents');
    }
}
