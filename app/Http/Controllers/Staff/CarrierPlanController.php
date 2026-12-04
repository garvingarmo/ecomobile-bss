<?php

namespace App\Http\Controllers\Staff;

use App\Carriers\PlanFormats\PlanFormats;
use App\Models\Carrier;
use App\Models\CarrierFeature;
use App\Models\CarrierPlan;
use App\Models\CarrierPlanCost;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** A carrier's own plans (with wholesale cost history) and features (SOCs). Changes: admin. */
class CarrierPlanController
{
    public function index(Request $request, Carrier $carrier): View
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(CarrierPlan::STATUSES)], 'used' => ['nullable', 'in:yes,no'], 'q' => ['nullable', 'string', 'max:60']]);
        $plans = $carrier->plans()->with('billingCode')
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('code', 'like', "%{$v}%")->orWhere('name', 'like', "%{$v}%")))
            ->orderByRaw("case status when 'live' then 0 when 'unconfirmed' then 1 else 2 end")->orderBy('code')->get();
        $usedBy = $this->usedBy($plans->pluck('id')->all());
        if (($f['used'] ?? null) !== null) {
            $plans = $plans->filter(fn ($p) => ($f['used'] === 'yes') === isset($usedBy[$p->id]))->values();
        }

        return view('staff.carriers.plans', [
            'carrier' => $carrier, 'plans' => $plans, 'usedBy' => $usedBy, 'f' => $f,
            'format' => PlanFormats::for($carrier),
            'features' => $carrier->features()->orderBy('code')->get(),
        ]);
    }

    /** carrier_plan_id => EcoMobile plans currently mapped to it. */
    private function usedBy(array $carrierPlanIds): array
    {
        return \App\Models\PlanCarrierMapping::with('plan')->whereIn('carrier_plan_id', $carrierPlanIds)
            ->where('effective_from', '<=', now())->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()))
            ->get()->groupBy('carrier_plan_id')->map(fn ($ms) => $ms->pluck('plan')->filter()->unique('id')->values())->all();
    }

    public function form(Carrier $carrier, ?CarrierPlan $plan = null): View
    {
        abort_if($plan && $plan->carrier_id !== $carrier->id, 404);

        $plan ??= new CarrierPlan(['status' => 'unconfirmed', 'esim_allowed' => true, 'byod_allowed' => true]);
        $format = PlanFormats::for($carrier);
        // Values saved in another format version (or by the general form) are shown as they are, with empty fields.
        $values = ($plan->raw['format'] ?? null) === $format?->id() ? ($plan->raw['values'] ?? []) : [];

        return view($format ? 'staff.carriers.plan-form-format' : 'staff.carriers.plan-form',
            ['carrier' => $carrier, 'plan' => $plan, 'format' => $format, 'values' => $values,
                'usedBy' => $plan->exists ? ($this->usedBy([$plan->id])[$plan->id] ?? collect()) : collect(),
                'fields' => $format ? PlanFormats::fields($format, $carrier) : []]);
    }

    public function save(Request $request, Carrier $carrier, ?CarrierPlan $plan = null): RedirectResponse
    {
        abort_if($plan && $plan->carrier_id !== $carrier->id, 404);
        if ($format = PlanFormats::for($carrier)) {
            return $this->saveFormat($request, $carrier, $plan, $format);
        }
        $num = ['nullable', 'integer', 'min:0', 'max:100000000'];
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', Rule::unique('carrier_plans')->where('carrier_id', $carrier->id)->ignore($plan?->id)],
            'name' => ['required', 'string', 'max:150'],
            'status' => ['required', Rule::in(CarrierPlan::STATUSES)],
            'data_mb' => $num, 'high_speed_mb' => $num, 'hotspot_mb' => $num, 'talk_minutes' => $num, 'texts' => $num,
            'validity_days' => ['nullable', 'integer', 'min:1', 'max:3660'],
            'balances_at_renewal' => ['nullable', 'in:reset,carry_over'],
            'carrier_enforces_expiry' => ['nullable', 'in:0,1'],
            'area_limits' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        foreach (['unlimited_talk', 'unlimited_text', 'unlimited_data', 'international', 'esim_allowed', 'byod_allowed', 'pool_capable'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        $data['carrier_enforces_expiry'] = $request->filled('carrier_enforces_expiry') ? (bool) $request->input('carrier_enforces_expiry') : null;

        $plan ??= new CarrierPlan(['carrier_id' => $carrier->id]);
        $plan->fill($data)->save();

        return redirect()->route('staff.carriers.plans', $carrier)->with('ok', "Plan {$plan->code} saved.");
    }

    /** A carrier with its own plan format: its values are kept as given, the standard columns are translated from them. */
    private function saveFormat(Request $request, Carrier $carrier, ?CarrierPlan $plan, \App\Carriers\PlanFormats\PlanFormat $format): RedirectResponse
    {
        $codeKey = $format->codeField();
        $request->validate(array_merge(PlanFormats::rules($format, $carrier), [
            "v.{$codeKey}" => ['required', 'string', 'max:60', Rule::unique('carrier_plans', 'code')->where('carrier_id', $carrier->id)->ignore($plan?->id)],
            'status' => ['required', Rule::in(CarrierPlan::STATUSES)],
            'area_limits' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]));
        $values = PlanFormats::values($format, $request);

        $plan ??= new CarrierPlan(['carrier_id' => $carrier->id]);
        $plan->fill($format->standard($values) + [
            'billing_code_id' => PlanFormats::billingCodeId($format, $carrier, $values),
            'status' => $request->input('status'),
            'esim_allowed' => $request->boolean('esim_allowed'), 'byod_allowed' => $request->boolean('byod_allowed'),
            'pool_capable' => $request->boolean('pool_capable'),
            'area_limits' => $request->input('area_limits'), 'notes' => $request->input('notes'),
            'raw' => ['format' => $format->id(), 'values' => $values],
        ])->save();

        return redirect()->route('staff.carriers.plans.edit', [$carrier, $plan])->with('ok', "Plan {$plan->code} saved.");
    }

    public function cost(Request $request, Carrier $carrier, CarrierPlan $plan): RedirectResponse
    {
        abort_if($plan->carrier_id !== $carrier->id, 404);
        $data = $request->validate([
            'monthly' => ['required', 'numeric', 'min:0', 'max:100000'],
            'effective_from' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        // The previous open cost ends the day before the new one starts.
        CarrierPlanCost::where('carrier_plan_id', $plan->id)->whereNull('effective_to')->where('effective_from', '<', $data['effective_from'])
            ->update(['effective_to' => date('Y-m-d', strtotime($data['effective_from'].' -1 day'))]);
        CarrierPlanCost::create([
            'carrier_plan_id' => $plan->id, 'monthly_cents' => (int) round($data['monthly'] * 100),
            'effective_from' => $data['effective_from'], 'set_by' => $request->user()->name.' <'.$request->user()->email.'>',
            'note' => $data['note'] ?? null,
        ]);

        return back()->with('ok', "Cost of {$plan->code} set from {$data['effective_from']}.");
    }

    public function feature(Request $request, Carrier $carrier, ?CarrierFeature $feature = null): RedirectResponse
    {
        abort_if($feature && $feature->carrier_id !== $carrier->id, 404);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', Rule::unique('carrier_features')->where('carrier_id', $carrier->id)->ignore($feature?->id)],
            'name' => ['required', 'string', 'max:150'],
            'kind' => ['required', Rule::in(CarrierFeature::KINDS)],
            'order_rule' => ['nullable', 'string', 'max:255'],
            'monthly' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'status' => ['required', 'in:live,retired'],
        ]);
        $feature ??= new CarrierFeature(['carrier_id' => $carrier->id]);
        $feature->fill([
            'code' => $data['code'], 'name' => $data['name'], 'kind' => $data['kind'], 'order_rule' => $data['order_rule'] ?? null,
            'status' => $data['status'], 'default_on' => $request->boolean('default_on'),
            'needs' => $request->boolean('needs_e911') ? ['e911_address'] : [],
            'monthly_cents' => isset($data['monthly']) ? (int) round($data['monthly'] * 100) : null,
        ])->save();

        return back()->with('ok', "Feature {$feature->code} saved.");
    }
}
