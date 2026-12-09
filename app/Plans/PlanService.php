<?php

namespace App\Plans;

use App\Models\CarrierPlan;
use App\Models\Plan;
use App\Models\PlanCarrierMapping;
use App\Models\PlanChange;
use App\Models\PlanLineDiscount;
use App\Models\PlanPrice;
use App\Models\PlanStatePrice;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Every change to a plan goes through here and is recorded in plan_changes with who and why.
 * Prices are never edited: a new price ends the current one (owner, Dec 3 2026).
 */
class PlanService
{
    /** Fields edited on the plan form. */
    public const DETAIL_FIELDS = ['kind', 'addon_validity', 'addon_type', 'ild_kind', 'internal_name', 'portal_plan_id', 't5_plan_code', 'name', 'badge', 'description', 'plan_type', 'service_type', 'account_type',
        'group', 'display_order', 'max_lines', 'networks', 'unlimited_talk', 'unlimited_text', 'unlimited_data',
        'talk_minutes', 'texts', 'data_mb', 'high_speed_mb', 'after_high_speed', 'hotspot_mb', 'international', 'roaming',
        'cycle_type', 'cycle_days', 'states', 'channels', 'in_activation_wizard', 'allow_new', 'allow_port_in', 'esim_allowed', 'physical_allowed',
        'byod_only', 'seller_roles', 'auto_renew_allowed', 'autopay_allowed', 'grace_days', 'number_retention_days', 'reactivation_fee_cents', 'grace_status',
        'after_grace_status', 'fallback_plan_id', 'notifications', 'max_cycles_per_customer', 'advance_months_max',
        'advance_discount_pct', 'autopay_discount_card_cents', 'autopay_discount_bank_cents', 'tax_mode',
        'tax_product_code', 'regulatory_fee'];

    public function create(array $data, string $by, string $reason): Plan
    {
        return DB::transaction(function () use ($data, $by, $reason) {
            $plan = Plan::create(['code' => strtoupper($data['code']), 'status' => 'draft']
                + array_intersect_key($data, array_flip(self::DETAIL_FIELDS)));
            $this->log($plan, 'created', null, $by, $reason);

            return $plan;
        });
    }

    public function update(Plan $plan, array $data, string $by, string $reason): array
    {
        $data = array_intersect_key($data, array_flip(self::DETAIL_FIELDS));
        if (isset($data['fallback_plan_id']) && (int) $data['fallback_plan_id'] === $plan->id) {
            throw new InvalidArgumentException('A plan cannot fall back to itself.');
        }

        $diff = [];
        foreach ($data as $field => $value) {
            $old = $plan->getAttribute($field);
            $plan->setAttribute($field, $value);
            if ($plan->isDirty($field)) {
                $diff[$field] = [$old, $plan->getAttribute($field)];
            }
        }
        if ($diff === []) {
            return [];
        }

        DB::transaction(function () use ($plan, $diff, $by, $reason) {
            $plan->save();
            $this->log($plan, 'details', $diff, $by, $reason);
        });

        return $diff;
    }

    /**
     * New price from $from (default now). The price in force then ends at that moment; a later scheduled price is
     * replaced. Existing lines get it immediately or at their next renewal.
     */
    public function setPrice(Plan $plan, array $cents, ?\DateTimeInterface $from, string $existingLines, string $by, string $reason): PlanPrice
    {
        if (! in_array($existingLines, ['immediate', 'next_renewal'], true)) {
            throw new InvalidArgumentException('Existing lines: immediate or next_renewal.');
        }
        $from = $from ? \Illuminate\Support\Carbon::instance($from) : now();
        if ($from->lt(now()->subMinute())) {
            throw new InvalidArgumentException('A price cannot start in the past.');
        }

        return DB::transaction(function () use ($plan, $cents, $from, $existingLines, $by, $reason) {
            // Scheduled prices that would start after this one are dropped (replaced by this one).
            PlanPrice::where('plan_id', $plan->id)->where('effective_from', '>', $from)->delete();
            PlanPrice::where('plan_id', $plan->id)->where('effective_from', '<=', $from)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $from))
                ->update(['effective_to' => $from]);

            $row = PlanPrice::create([
                'plan_id' => $plan->id,
                'price_cents' => $cents['price'],
                'activation_fee_cents' => $cents['activation_fee'] ?? 0,
                'sim_fee_cents' => $cents['sim_fee'] ?? 0,
                'first_line_cents' => $cents['first_line'] ?? null,
                'extra_line_cents' => $cents['extra_line'] ?? null,
                'effective_from' => $from,
                'existing_lines' => $existingLines,
                'set_by' => mb_substr($by, 0, 150),
                'reason' => mb_substr($reason, 0, 255),
            ]);
            $this->log($plan, 'price', ['price_cents' => [null, $row->price_cents], 'from' => [null, $from->toDateTimeString()],
                'existing_lines' => [null, $existingLines]], $by, $reason);

            return $row;
        });
    }

    public function setStatePrice(Plan $plan, string $state, array $cents, ?\DateTimeInterface $from, string $by, string $reason): PlanStatePrice
    {
        $state = strtoupper($state);
        if (! preg_match('/^[A-Z]{2}$/', $state)) {
            throw new InvalidArgumentException('State: two letters.');
        }
        $from = $from ? \Illuminate\Support\Carbon::instance($from) : now();

        return DB::transaction(function () use ($plan, $state, $cents, $from, $by, $reason) {
            PlanStatePrice::where('plan_id', $plan->id)->where('state', $state)->where('effective_from', '>', $from)->delete();
            PlanStatePrice::where('plan_id', $plan->id)->where('state', $state)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $from))
                ->update(['effective_to' => $from]);
            $row = PlanStatePrice::create(['plan_id' => $plan->id, 'state' => $state, 'price_cents' => $cents['price'],
                'activation_fee_cents' => $cents['activation_fee'] ?? null, 'sim_fee_cents' => $cents['sim_fee'] ?? null,
                'effective_from' => $from, 'set_by' => mb_substr($by, 0, 150)]);
            $this->log($plan, 'state_price', ['state' => [null, $state], 'price_cents' => [null, $row->price_cents]], $by, $reason);

            return $row;
        });
    }

    public function endStatePrice(Plan $plan, string $state, string $by, string $reason): int
    {
        $n = PlanStatePrice::where('plan_id', $plan->id)->where('state', strtoupper($state))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()))
            ->update(['effective_to' => now()]);
        if ($n) {
            $this->log($plan, 'state_price', ['state' => [strtoupper($state), null]], $by, $reason);
        }

        return $n;
    }

    /** @param  array<int, int>  $discounts  line count => cents per line */
    public function setLineDiscounts(Plan $plan, array $discounts, string $by, string $reason): void
    {
        DB::transaction(function () use ($plan, $discounts, $by, $reason) {
            $old = $plan->lineDiscounts()->pluck('discount_cents', 'line_count')->all();
            PlanLineDiscount::where('plan_id', $plan->id)->delete();
            foreach ($discounts as $count => $cents) {
                if ($count >= 2 && $cents > 0) {
                    PlanLineDiscount::create(['plan_id' => $plan->id, 'line_count' => $count, 'discount_cents' => $cents]);
                }
            }
            $this->log($plan, 'discounts', ['line_discounts' => [$old, $plan->lineDiscounts()->pluck('discount_cents', 'line_count')->all()]], $by, $reason);
        });
    }

    public function addMapping(Plan $plan, CarrierPlan $carrierPlan, array $data, string $by, string $reason): PlanCarrierMapping
    {
        $carrier = $carrierPlan->carrier;
        if (array_diff($carrier->networks ?? [], $plan->networks ?? []) === $carrier->networks) {
            throw new InvalidArgumentException("{$carrier->name} is not on a network this plan is sold on.");
        }
        if ($carrierPlan->status === 'retired') {
            throw new InvalidArgumentException("Carrier plan {$carrierPlan->code} is retired.");
        }

        return DB::transaction(function () use ($plan, $carrierPlan, $carrier, $data, $by, $reason) {
            $from = isset($data['effective_from']) ? \Illuminate\Support\Carbon::parse($data['effective_from']) : now();
            // One mapping per carrier at a time: the current one ends.
            PlanCarrierMapping::where('plan_id', $plan->id)->where('carrier_id', $carrier->id)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $from))
                ->update(['effective_to' => $from]);
            if (! empty($data['esim_route'])) {
                // Only one eSIM route per network: the others on the same networks stop being the route.
                $sameNetwork = PlanCarrierMapping::where('plan_id', $plan->id)->where('esim_route', true)
                    ->whereNull('effective_to')->with('carrier')->get()
                    ->filter(fn ($m) => array_intersect($m->carrier->networks ?? [], $carrier->networks ?? []) !== []);
                foreach ($sameNetwork as $m) {
                    $m->update(['esim_route' => false]);
                }
            }

            $m = PlanCarrierMapping::create([
                'plan_id' => $plan->id, 'carrier_id' => $carrier->id, 'carrier_plan_id' => $carrierPlan->id,
                'billing_code' => $data['billing_code'] ?? null, 'features' => array_values(array_filter($data['features'] ?? [])),
                'esim_route' => ! empty($data['esim_route']), 'effective_from' => $from,
                'publish_status' => $data['publish_status'] ?? 'not_published', 'notes' => $data['notes'] ?? null,
            ]);
            $this->log($plan, 'mapping', ['carrier' => [null, $carrier->code], 'carrier_plan' => [null, $carrierPlan->code],
                'esim_route' => [null, $m->esim_route]], $by, $reason);

            return $m;
        });
    }

    public function endMapping(PlanCarrierMapping $m, string $by, string $reason): void
    {
        $m->update(['effective_to' => now(), 'esim_route' => false]);
        $this->log($m->plan, 'mapping', ['carrier' => [$m->carrier->code, null]], $by, $reason);
    }

    /** What stops the plan from being sold. Empty = it can be active. */
    public function problems(Plan $plan): array
    {
        $p = [];
        if (app(PlanPricing::class)->current($plan) === null) {
            $p[] = 'No price.';
        }
        $mappings = $plan->activeMappings();
        $ild = $plan->kind === 'addon' && $plan->addon_type === 'ild' && $plan->ild_kind !== null;   // delivered by NetworkIP
        if ($mappings->isEmpty() && trim((string) $plan->t5_plan_code) === '' && ! $ild) {
            // a plan with a Telgoo5 plan code is sold through Telgoo5 (it knows the carrier plan); otherwise a carrier is needed
            $p[] = 'No carrier mapping: at least one carrier (or a Telgoo5 plan code) is needed before the plan can be activated.';
        }
        foreach ($mappings as $m) {
            $cp = $m->carrierPlan;
            if ($cp->status !== 'live') {
                $p[] = "{$m->carrier->name}: carrier plan {$cp->code} is {$cp->status}.";
            }
            // A carrier whose cost is per line needs a billing code on the carrier plan (decision 30).
            if (\App\Carriers\PlanFormats\PlanFormats::for($m->carrier)?->costPerLine()) {
                if ($cp->billingCode === null) {
                    $p[] = "{$m->carrier->name}: carrier plan {$cp->code} has no billing code.";
                } elseif ($cp->billingCode->status !== 'live') {
                    $p[] = "{$m->carrier->name}: billing code {$cp->billingCode->code} of plan {$cp->code} is {$cp->billingCode->status}.";
                }
            }
        }
        if (empty($plan->channels)) {
            $p[] = 'No sales channel.';
        }
        if ($plan->esim_allowed && ! $plan->byod_only && $mappings->isNotEmpty() && ! $mappings->contains('esim_route', true)) {
            $p[] = 'eSIM is allowed but no carrier is the eSIM route.';
        }

        return $p;
    }

    /** Talk or texts at or above this count are treated as unlimited when comparing with a carrier plan. */
    public const UNLIMITED_FROM = 10000;

    /**
     * Where the plan promises more than a carrier plan it is sold on gives. Not blocking: staff decide.
     *
     * @return list<string>
     */
    public function warnings(Plan $plan): array
    {
        $w = [];
        $unlimited = fn (bool $flag, ?int $n) => $flag || ($n !== null && $n >= self::UNLIMITED_FROM);
        foreach ($plan->activeMappings() as $m) {
            $cp = $m->carrierPlan;
            $at = "{$m->carrier->name} {$cp->code}";
            if ($plan->unlimited_talk && ! $unlimited((bool) $cp->unlimited_talk, $cp->talk_minutes)) {
                $w[] = "Unlimited talk, but {$at} gives ".\App\Support\Fmt::number($cp->talk_minutes).' minutes.';
            } elseif (! $plan->unlimited_talk && $plan->talk_minutes !== null && ! $unlimited((bool) $cp->unlimited_talk, $cp->talk_minutes) && $plan->talk_minutes > (int) $cp->talk_minutes) {
                $w[] = number_format($plan->talk_minutes)." minutes, but {$at} gives ".\App\Support\Fmt::number($cp->talk_minutes).'.';
            }
            if ($plan->unlimited_text && ! $unlimited((bool) $cp->unlimited_text, $cp->texts)) {
                $w[] = "Unlimited text, but {$at} gives ".\App\Support\Fmt::number($cp->texts).' texts.';
            } elseif (! $plan->unlimited_text && $plan->texts !== null && ! $unlimited((bool) $cp->unlimited_text, $cp->texts) && $plan->texts > (int) $cp->texts) {
                $w[] = number_format($plan->texts)." texts, but {$at} gives ".\App\Support\Fmt::number($cp->texts).'.';
            }
            if ($plan->unlimited_data && ! $cp->unlimited_data) {
                $w[] = "Unlimited data, but {$at} gives ".\App\Support\Fmt::data($cp->data_mb).'.';
            }
            if (! $cp->unlimited_data && $plan->high_speed_mb !== null && $cp->high_speed_mb !== null && $plan->high_speed_mb > $cp->high_speed_mb) {
                $w[] = \App\Support\Fmt::data($plan->high_speed_mb)." high speed, but {$at} gives ".\App\Support\Fmt::data($cp->high_speed_mb).'.';
            }
            if (! $cp->unlimited_data && ! $plan->unlimited_data && $plan->data_mb !== null && $cp->data_mb !== null && $plan->data_mb > $cp->data_mb) {
                $w[] = \App\Support\Fmt::data($plan->data_mb)." data in total, but {$at} gives ".\App\Support\Fmt::data($cp->data_mb).'.';
            }
            $days = $plan->cycle_type === 'month' ? 31 : $plan->cycle_days;
            if ($cp->validity_days !== null && $days > $cp->validity_days) {
                $w[] = ($plan->cycle_type === 'month' ? 'A calendar month' : "{$plan->cycle_days} days").", but {$at} lasts {$cp->validity_days} days.";
            }
            if ($cp->hotspot_mb === 0 && ($plan->hotspot_mb === null || $plan->hotspot_mb > 0)) {
                $w[] = 'Hotspot '.($plan->hotspot_mb === null ? 'not limited' : \App\Support\Fmt::data($plan->hotspot_mb)).", but {$at} blocks tethering.";
            }
            if ($plan->international && ! $cp->international) {
                $w[] = "International, but {$at} has no international.";
            }
            if ($plan->esim_allowed && ! $plan->byod_only && $m->esim_route && ! $cp->esim_allowed) {
                $w[] = "eSIM route is {$at}, but that carrier plan does not allow eSIM.";
            }
        }

        return array_values(array_unique($w));
    }

    /** A top-up the plan brings free (at activation and every renewal, or only at activation). */
    public function linkAddon(Plan $plan, Plan $addon, string $given, string $by, string $reason): void
    {
        if ($plan->kind !== 'plan' || $addon->kind !== 'addon') {
            throw new InvalidArgumentException('Only a top-up can be linked to a plan.');
        }
        if (! array_key_exists($given, Plan::LINK_GIVEN)) {
            throw new InvalidArgumentException('Unknown choice.');
        }
        $plan->linkedAddons()->syncWithoutDetaching([$addon->id => ['given' => $given]]);
        $plan->linkedAddons()->updateExistingPivot($addon->id, ['given' => $given]);
        $this->log($plan, 'linked_addon', ['addon' => [null, $addon->code], 'given' => [null, $given]], $by, $reason);
    }

    public function unlinkAddon(Plan $plan, Plan $addon, string $by, string $reason): void
    {
        $plan->linkedAddons()->detach($addon->id);
        $this->log($plan, 'linked_addon', ['addon' => [$addon->code, null]], $by, $reason);
    }

    public function setStatus(Plan $plan, string $status, string $by, string $reason): void
    {
        if (! in_array($status, Plan::STATUSES, true)) {
            throw new InvalidArgumentException('Unknown status.');
        }
        if ($status === 'active' && ($problems = $this->problems($plan)) !== []) {
            throw new InvalidArgumentException('Not ready to sell: '.implode(' ', $problems));
        }
        $old = $plan->status;
        $plan->update(['status' => $status]);
        $this->log($plan, 'status', ['status' => [$old, $status]], $by, $reason);
    }

    /** A copy as a new draft: details, current price, line discounts and current mappings (not published). */
    public function clone(Plan $plan, string $newCode, string $by, string $reason): Plan
    {
        return DB::transaction(function () use ($plan, $newCode, $by, $reason) {
            $copy = $this->create(['code' => $newCode] + $plan->only(array_diff(self::DETAIL_FIELDS, ['portal_plan_id']))
                + ['internal_name' => $plan->internal_name.' (copy)'], $by, $reason);
            $copy->update(['internal_name' => $plan->internal_name.' (copy)']);

            if ($price = app(PlanPricing::class)->current($plan)) {
                $this->setPrice($copy, $price, null, 'next_renewal', $by, "Copied from {$plan->code}");
            }
            foreach ($plan->lineDiscounts as $d) {
                PlanLineDiscount::create(['plan_id' => $copy->id, 'line_count' => $d->line_count, 'discount_cents' => $d->discount_cents]);
            }
            foreach ($plan->activeMappings() as $m) {
                PlanCarrierMapping::create($m->only(['carrier_id', 'carrier_plan_id', 'billing_code', 'features', 'esim_route', 'notes'])
                    + ['plan_id' => $copy->id, 'effective_from' => now(), 'publish_status' => 'not_published']);
            }
            $this->log($plan, 'cloned', ['copy' => [null, $copy->code]], $by, $reason);

            return $copy;
        });
    }

    private function log(Plan $plan, string $what, ?array $changes, string $by, string $reason): void
    {
        PlanChange::create(['plan_id' => $plan->id, 'what' => $what, 'changes' => $changes,
            'by' => mb_substr($by, 0, 150), 'reason' => mb_substr($reason, 0, 255)]);
    }
}
