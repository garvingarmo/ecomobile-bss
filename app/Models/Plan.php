<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A plan EcoMobile sells (docs/plan-structure.md). The BSS is the source of plans (owner, Dec 3 2026). */
class Plan extends Model
{
    public const KINDS = ['plan' => 'Plan', 'addon' => 'Data top-up / add-on'];

    public const ADDON_VALIDITY = ['period' => 'Until the end of the line\'s plan period', 'days' => 'A number of days from purchase'];

    /** Top-up types (owner, Dec 9 2026): DATA, ILD, INSURANCE, FEATURE, TOPUP, ADDON. */
    public const ADDON_TYPES = ['data' => 'Data', 'ild' => 'ILD', 'insurance' => 'Insurance', 'feature' => 'Feature', 'topup' => 'Top-up', 'addon' => 'Add-on'];

    public const ILD_KINDS = ['unlimited' => 'Unlimited ILD', 'paygo' => 'PayGo (pay as you go)', 'promo' => 'Promo'];

    public const LINK_GIVEN = ['activation_renewal' => 'At activation and every renewal', 'activation' => 'Only at activation'];

    public const PLAN_TYPES = ['talk_text_data' => 'Talk, text & data', 'data_only' => 'Data only', 'talk_text' => 'Talk & text', 'other' => 'Other'];
    public const ACCOUNT_TYPES = ['single' => 'Single line', 'family' => 'Family (shared balance)', 'multi_line' => 'Multi-line (own balances)'];
    public const GROUPS = ['regular' => 'Regular', 'visitor' => 'Visitor', 'talk_text' => 'Talk & text', 'verification' => 'Verification'];
    public const STATUSES = ['draft', 'active', 'hidden', 'retired'];
    /** How a plan's new lines are activated (owner, Dec 10 2026): chosen on the plan. */
    public const ACTIVATE_VIA = ['telgoo5' => 'Through Telgoo5', 'carrier' => 'Directly with the carrier'];

    public const CHANNELS = ['portal' => 'Dealer portal', 'myaccount' => 'My Account', 'activate' => 'Self-activation', 'csr' => 'CSR (BSS activation screens)', 'api' => 'Partner API', 'app' => 'Mobile app', 'ivr' => 'Phone (IVR)'];
    public const NETWORKS = ['tmo' => 'T-Mobile', 'att' => 'AT&T', 'vzw' => 'Verizon'];

    protected $fillable = ['code', 'kind', 'addon_validity', 'addon_type', 'ild_kind', 'portal_plan_id', 't5_plan_code', 'activate_via', 'internal_name', 'name', 'badge', 'description', 'plan_type', 'service_type', 'account_type',
        'group', 'status', 'display_order', 'max_lines', 'networks', 'unlimited_talk', 'unlimited_text', 'unlimited_data',
        'talk_minutes', 'texts', 'data_mb', 'high_speed_mb', 'after_high_speed', 'hotspot_mb', 'international', 'roaming',
        'cycle_type', 'cycle_days', 'states', 'channels', 'in_activation_wizard', 'allow_new', 'allow_port_in', 'esim_allowed', 'physical_allowed',
        'byod_only', 'seller_roles', 'auto_renew_allowed', 'autopay_allowed', 'grace_days', 'number_retention_days', 'reactivation_fee_cents', 'grace_status',
        'after_grace_status', 'fallback_plan_id', 'notifications', 'max_cycles_per_customer', 'advance_months_max',
        'advance_discount_pct', 'autopay_discount_card_cents', 'autopay_discount_bank_cents', 'tax_mode',
        'tax_product_code', 'regulatory_fee'];

    protected function casts(): array
    {
        return [
            'networks' => 'array', 'states' => 'array', 'channels' => 'array', 'seller_roles' => 'array',
            'unlimited_talk' => 'boolean', 'unlimited_text' => 'boolean', 'unlimited_data' => 'boolean',
            'international' => 'boolean', 'roaming' => 'boolean', 'in_activation_wizard' => 'boolean', 'allow_new' => 'boolean', 'allow_port_in' => 'boolean',
            'esim_allowed' => 'boolean', 'physical_allowed' => 'boolean', 'byod_only' => 'boolean',
            'auto_renew_allowed' => 'boolean', 'autopay_allowed' => 'boolean', 'notifications' => 'boolean',
            'regulatory_fee' => 'boolean',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class)->orderByDesc('effective_from')->orderByDesc('id');
    }

    public function statePrices(): HasMany
    {
        return $this->hasMany(PlanStatePrice::class)->orderBy('state')->orderByDesc('effective_from');
    }

    /** Top-ups bundled in this plan, given free with it (bundled top-ups; owner, Dec 9 2026). */
    public function linkedAddons(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'plan_linked_addons', 'plan_id', 'addon_id')->withPivot('given')->withTimestamps()->orderBy('display_order');
    }

    public function lineDiscounts(): HasMany
    {
        return $this->hasMany(PlanLineDiscount::class)->orderBy('line_count');
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(PlanCarrierMapping::class)->orderByDesc('effective_from');
    }

    public function changes(): HasMany
    {
        return $this->hasMany(PlanChange::class)->orderByDesc('id');
    }

    public function fallback(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'fallback_plan_id');
    }

    /** Mappings in force at a moment (default now). */
    public function activeMappings(?\DateTimeInterface $at = null)
    {
        $at ??= now();

        return $this->hasMany(PlanCarrierMapping::class)->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))->with(['carrier', 'carrierPlan'])->get();
    }

    public function soldIn(string $state): bool
    {
        return $this->states === null || in_array(strtoupper($state), $this->states, true);
    }

    /**
     * The plan's lifecycle values (decision 35): its own where set, otherwise the default for its service type
     * (Settings → Plans and lifecycle, prepaid or postpaid). Postpaid also has suspended_days (company default only).
     *
     * @return array<string, array{value: int, own: bool}>
     */
    public function lifecycle(): array
    {
        $prefix = $this->service_type === 'postpaid' ? 'plans.postpaid.' : 'plans.';
        $out = [];
        foreach (['grace_days', 'number_retention_days', 'reactivation_fee_cents'] as $k) {
            $own = $this->$k !== null;
            $out[$k] = ['value' => $own ? (int) $this->$k : (int) \App\Support\Settings::get($prefix.$k), 'own' => $own];
        }
        if ($this->service_type === 'postpaid') {
            $out['suspended_days'] = ['value' => (int) \App\Support\Settings::get('plans.postpaid.suspended_days'), 'own' => false];
        }

        return $out;
    }

    /** How the plan's prices are shown: its own setting, or the default for its service type (prepaid / postpaid). */
    public function taxDisplay(): string
    {
        return $this->tax_mode ?? \App\Support\Settings::get($this->service_type === 'postpaid' ? 'plans.postpaid.tax_display' : 'plans.tax_display');
    }

    /** 'telgoo5' or 'carrier': the plan's setting, else Telgoo5 when it has a Telgoo5 code. */
    public function activatesVia(): string
    {
        return $this->activate_via ?: (trim((string) $this->t5_plan_code) !== '' ? 'telgoo5' : 'carrier');
    }
}
