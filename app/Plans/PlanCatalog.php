<?php

namespace App\Plans;

use App\Models\Carrier;
use App\Models\Plan;
use App\Models\ServiceZip;
use App\Support\Settings;
use Illuminate\Support\Collection;

/**
 * What a channel may sell (the BSS is the source of plans; the portal reads them here). Owner's rules (Dec 3 2026):
 * physical SIM → only plans mapped to the SIM's carrier; eSIM → plans with an eSIM route on the network.
 * Answers use neutral words: never a carrier name.
 */
class PlanCatalog
{
    public function __construct(private readonly PlanPricing $pricing) {}

    /**
     * @param  array{channel?: string, state?: string, zip?: string, network?: string, sim?: string, carrier?: string, group?: string}  $f
     * @return array{plans?: list<array>, error?: string}
     */
    public function available(array $f): array
    {
        $state = isset($f['state']) ? strtoupper($f['state']) : null;
        // The service area is PWG's T-Mobile footprint (owner, Dec 10 2026): it limits T-Mobile plans only.
        $outsideTmo = false;
        if (! empty($f['zip'])) {
            $zip = ServiceZip::find($f['zip']);
            if ($zip === null || ! $zip->active) {
                if (($f['network'] ?? null) === 'tmo') {
                    return ['error' => 'outside_service_area'];
                }
                $outsideTmo = true;
            }
            $state = $zip?->state ?? $state;
        }

        $carrierId = ! empty($f['carrier']) ? Carrier::where('code', $f['carrier'])->value('id') : null;
        if (! empty($f['carrier']) && $carrierId === null) {
            return ['error' => 'unknown_sim_source'];
        }

        $plans = Plan::where('status', 'active')->where('kind', 'plan')->orderBy('display_order')->orderBy('name')->get()
            ->filter(function (Plan $p) use ($f, $state, $carrierId, $outsideTmo) {
                if (! empty($f['channel']) && ! in_array($f['channel'], $p->channels ?? [], true)) {
                    return false;
                }
                if (! empty($f['group']) && $p->group !== $f['group']) {
                    return false;
                }
                if (! empty($f['network']) && ! in_array($f['network'], $p->networks ?? [], true)) {
                    return false;
                }
                if ($outsideTmo && array_diff((array) $p->networks, ['tmo']) === []) {
                    return false;   // a T-Mobile-only plan outside the T-Mobile footprint
                }
                if ($state !== null && ! $p->soldIn($state)) {
                    return false;
                }
                $sim = $f['sim'] ?? null;
                if ($sim === 'esim' && ! $p->esim_allowed) {
                    return false;
                }
                if ($sim === 'physical' && (! $p->physical_allowed || $p->byod_only)) {
                    return false;
                }

                $mappings = $p->activeMappings();
                if ($p->activatesVia() === 'telgoo5') {
                    // activated through Telgoo5 (the plan says so; Telgoo5 knows the carrier plan)
                    if (trim((string) $p->t5_plan_code) === '') {
                        return false;
                    }
                    $carrier = $carrierId !== null ? Carrier::find($carrierId) : null;

                    return ($carrier === null || \App\Telgoo5\Activation::code($carrier) !== null) && $this->pricing->current($p, $state) !== null;
                }
                if ($mappings->isEmpty()) {
                    return false;   // directly with the carrier: needs a carrier plan
                }
                if ($carrierId !== null && ! $mappings->contains('carrier_id', $carrierId)) {
                    return false;   // physical SIM: only its carrier's plans
                }
                if ($sim === 'esim' && ! $mappings->contains('esim_route', true)) {
                    return false;   // eSIM: the plan decides the carrier
                }

                return $this->pricing->current($p, $state) !== null;
            });

        return ['plans' => $plans->map(fn (Plan $p) => $this->present($p, $state))->values()->all()];
    }

    /**
     * Every plan an app may need (active, hidden, retired: old lines keep their plan), with every shared detail, for the
     * apps' own short-lived copy (owner, Dec 9 2026: one place for plans; each app has a Resync button). The version
     * changes whenever anything in the answer changes.
     *
     * @return array{version: string, generated_at: string, plans: list<array>}
     */
    public function sync(): array
    {
        $plans = Plan::whereIn('status', ['active', 'hidden', 'retired'])->where('kind', 'plan')->with(['lineDiscounts', 'linkedAddons'])->orderBy('display_order')->orderBy('code')->get()
            ->map(function (Plan $p) {
                $states = \App\Models\PlanStatePrice::where('plan_id', $p->id)->where('effective_from', '<=', now())
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()))->distinct()->pluck('state');
                $byState = [];
                foreach ($states->sort()->values() as $st) {
                    $byState[$st] = array_diff_key((array) $this->pricing->current($p, $st), ['source' => 1]);
                }

                return $this->present($p) + [
                    'status' => $p->status,
                    'networks' => array_values((array) $p->networks),
                    'states' => $p->states === null ? 'all' : array_values($p->states),
                    'channels' => array_values((array) $p->channels),
                    'service_type' => $p->service_type,
                    'legacy_plan_code' => $p->t5_plan_code,   // the current activation system's plan code (until it is retired)
                    'bundled_addons' => $p->linkedAddons->where('status', 'active')->map(fn (Plan $a) => ['code' => $a->code, 'given' => $a->pivot->given])->values()->all(),
                    'price_cents_by_state' => $byState ?: null,
                    'changed_at' => optional(\App\Models\PlanChange::where('plan_id', $p->id)->latest('id')->value('created_at'))->toIso8601String()
                        ?? $p->updated_at?->toIso8601String(),
                ];
            })->values()->all();
        // data top-ups and add-ons: bought on top of a line's plan (owner, Dec 9 2026: My Account sells them from the BSS)
        $addons = Plan::whereIn('status', ['active', 'hidden', 'retired'])->where('kind', 'addon')->orderBy('display_order')->orderBy('code')->get()
            ->map(function (Plan $p) {
                $price = $this->pricing->current($p);

                return ['code' => $p->code, 'name' => $p->name, 'description' => $p->description, 'short_name' => self::shortName($p),
                    'type' => $p->addon_type ?? 'data', 'ild_kind' => $p->ild_kind,
                    'data_mb' => $p->unlimited_data ? 'unlimited' : (int) ($p->high_speed_mb ?: $p->data_mb),
                    'validity' => $p->addon_validity === 'days' ? ['type' => 'days', 'days' => (int) $p->cycle_days] : ['type' => 'period'],
                    'price_cents' => $price ? array_diff_key($price, ['source' => 1, 'first_line' => 1, 'extra_line' => 1]) : null,
                    'tax' => $p->taxDisplay(), 'networks' => array_values((array) $p->networks),
                    'states' => $p->states === null ? 'all' : array_values($p->states), 'channels' => array_values((array) $p->channels),
                    'status' => $p->status, 'display_order' => $p->display_order, 'legacy_plan_code' => $p->t5_plan_code,
                    'changed_at' => optional(\App\Models\PlanChange::where('plan_id', $p->id)->latest('id')->value('created_at'))->toIso8601String()
                        ?? $p->updated_at?->toIso8601String()];
            })->values()->all();
        $version = substr(hash('sha256', json_encode([$plans, $addons])), 0, 16);

        return ['version' => $version, 'generated_at' => now()->toIso8601String(), 'plans' => $plans, 'addons' => $addons];
    }

    public static function shortName(Plan $p): string
    {
        if ($p->unlimited_data) {
            return 'Unlimited';
        }
        $mb = (int) ($p->high_speed_mb ?: $p->data_mb);
        if ($mb <= 0) {
            return 'No data';
        }

        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1, '.', ''), '0'), '.').'GB' : $mb.'MB';
    }

    public function present(Plan $p, ?string $state = null): array
    {
        $price = $this->pricing->current($p, $state);

        return [
            'code' => $p->code,
            'portal_plan_id' => $p->portal_plan_id,
            'name' => $p->name,
            'badge' => $p->badge,
            'description' => $p->description,
            'summary' => \App\Support\Fmt::allowance($p),
            'short_name' => self::shortName($p),   // "1GB", "No data", "Unlimited" (the portal's plan_description)
            'sale' => ['new' => (bool) ($p->allow_new ?? true), 'port_in' => (bool) ($p->allow_port_in ?? true)],   // e.g. "Unlimited talk and text · 1 GB high speed, then 128 kbps"
            'group' => $p->group,
            'plan_type' => $p->plan_type,
            'account_type' => $p->account_type,
            'max_lines' => $p->max_lines,
            'display_order' => $p->display_order,
            'in_activation_wizard' => $p->in_activation_wizard,
            'sim' => ['esim' => $p->esim_allowed, 'physical' => $p->physical_allowed, 'byod_only' => $p->byod_only],
            'allowances' => [
                'talk' => $p->unlimited_talk ? 'unlimited' : $p->talk_minutes,
                'text' => $p->unlimited_text ? 'unlimited' : $p->texts,
                'data_mb' => $p->unlimited_data ? 'unlimited' : $p->data_mb,
                'high_speed_mb' => $p->high_speed_mb,
                'after_high_speed' => $p->after_high_speed,
                'hotspot_mb' => $p->hotspot_mb,
                'international' => $p->international,
                'roaming' => $p->roaming,
            ],
            'cycle' => $p->cycle_type === 'month' ? 'calendar_month' : $p->cycle_days.'_days',
            'price_cents' => $price ? array_diff_key($price, ['source' => 1]) : null,
            'tax' => $p->taxDisplay(),
            'autopay_allowed' => $p->autopay_allowed,
            'autopay_discount_cents' => ['card' => $p->autopay_discount_card_cents, 'bank' => $p->autopay_discount_bank_cents],
            'advance' => ['months_max' => $p->advance_months_max, 'discount_pct' => $p->advance_discount_pct],
            'when_not_renewed' => collect($p->lifecycle())->map(fn ($x) => $x['value'])
                ->only(['grace_days', 'number_retention_days', 'reactivation_fee_cents'])->all(),
            'line_discounts_cents' => $p->lineDiscounts->pluck('discount_cents', 'line_count'),
        ];
    }
}
