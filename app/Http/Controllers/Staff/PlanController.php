<?php

namespace App\Http\Controllers\Staff;

use App\Models\Carrier;
use App\Models\CarrierPlan;
use App\Models\Plan;
use App\Models\PlanCarrierMapping;
use App\Plans\PlanForm;
use App\Plans\PlanPricing;
use App\Plans\PlanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/** Plans (docs/plan-structure.md). View: csr; changes: admin, always with a reason. */
class PlanController
{
    public function __construct(private readonly PlanService $plans, private readonly PlanPricing $pricing) {}

    private static function by(Request $r): string
    {
        return $r->user()->name.' <'.$r->user()->email.'>';
    }

    private static function fail(InvalidArgumentException $e, string $field = 'reason'): never
    {
        throw ValidationException::withMessages([$field => $e->getMessage()]);
    }

    public function index(Request $request, string $kind = 'plan'): View
    {
        $kind = $kind === 'addon' ? 'addon' : 'plan';   // Plans tab, or Data top-ups tab (owner, Dec 9 2026: separate)
        $f = $request->validate([
            'status' => ['nullable', 'in:draft,active,hidden,retired,all'], 'group' => ['nullable', 'string', 'max:20'],
            'carrier' => ['nullable', 'string', 'max:20'], 'network' => ['nullable', 'string', 'max:10'],
            'channel' => ['nullable', 'string', 'max:20'], 'q' => ['nullable', 'string', 'max:60'],
            'type' => ['nullable', 'in:'.implode(',', array_keys(Plan::ADDON_TYPES))],
        ]);
        $status = $f['status'] ?? 'all';
        $plans = Plan::query()->where('kind', $kind)->when($kind === 'addon' && ! empty($f['type']), fn ($q) => $q->where('addon_type', $f['type']))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($f['group'] ?? null, fn ($q, $v) => $q->where('group', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('code', 'like', "%{$v}%")->orWhere('name', 'like', "%{$v}%")->orWhere('internal_name', 'like', "%{$v}%")))
            ->orderByRaw("case status when 'active' then 0 when 'draft' then 1 when 'hidden' then 2 else 3 end")
            ->orderBy('display_order')->orderBy('name')->get()
            ->filter(fn (Plan $p) => (empty($f['network']) || in_array($f['network'], $p->networks ?? [], true))
                && (empty($f['channel']) || in_array($f['channel'], $p->channels ?? [], true)));

        $rows = $plans->map(fn (Plan $p) => $this->overview($p))
            ->filter(fn ($r) => empty($f['carrier']) || $r['mappings']->contains(fn ($m) => $m->carrier->code === $f['carrier']))
            ->values();

        return view('staff.plans.index', ['rows' => $rows, 'f' => $f + ['status' => $status], 'carriers' => Carrier::orderBy('id')->get(), 'kind' => $kind]);
    }

    /** Side by side: up to 4 plans. */
    public function compare(Request $request): View|RedirectResponse
    {
        $codes = array_slice(array_values(array_filter((array) $request->input('codes', []), 'is_string')), 0, 4);
        if (count($codes) < 2) {
            return redirect()->route('staff.plans')->withErrors(['codes' => 'Tick two to four plans to compare.']);
        }
        $plans = Plan::whereIn('code', $codes)->orderBy('display_order')->orderBy('name')->get();

        return view('staff.plans.compare', ['rows' => $plans->map(fn (Plan $p) => $this->overview($p))]);
    }

    /**
     * One plan at a glance: price, carriers with billing code and cost, readiness, warnings, wholesale and margin.
     *
     * @return array{plan: Plan, price: ?array, mappings: \Illuminate\Support\Collection, problems: list<string>, warnings: list<string>, wholesale: ?int, margin: ?int}
     */
    private function overview(Plan $plan): array
    {
        $price = $this->pricing->current($plan);
        $mappings = $plan->activeMappings()->load('carrierPlan.billingCode');
        // Wholesale a month for a line on this plan: the billing code's rate (cost per line), or the carrier plan's cost.
        $costs = $mappings->map(fn ($m) => $m->carrierPlan->billingCode?->costOn() ?? $m->carrierPlan->costOn())->filter(fn ($c) => $c !== null);
        $wholesale = $costs->isEmpty() ? null : (int) $costs->max();

        return [
            'plan' => $plan, 'price' => $price, 'mappings' => $mappings,
            'problems' => $this->plans->problems($plan), 'warnings' => $this->plans->warnings($plan),
            'wholesale' => $wholesale,
            'margin' => $price && $wholesale !== null ? $price['price'] - $wholesale : null,
        ];
    }

    public function show(Plan $plan): View
    {
        // All mappings (ended ones too) for the Carriers table; the rest from the overview.
        return view('staff.plans.show', [
            'mappings' => $plan->mappings()->with(['carrier', 'carrierPlan.billingCode'])->get(),
            'carrierPlans' => CarrierPlan::with('carrier')->where('status', '!=', 'retired')->orderBy('carrier_id')->orderBy('code')->get(),
            'carriers' => Carrier::orderBy('id')->get(),
        ] + $this->overview($plan));
    }

    /**
     * The plans as an editable grid (owner, Dec 9 2026): one row per plan, edit cells, Save. Filters as the list
     * (status, network, kind, search). Only changed cells are saved, plan by plan (App\Plans\PlanGrid).
     */
    public function grid(Request $request, \App\Plans\PlanGrid $grid): View|\Illuminate\Http\RedirectResponse
    {
        $f = $request->validate(['status' => ['nullable', 'in:draft,active,hidden,retired,all'], 'network' => ['nullable', 'in:tmo,att,vzw'],
            'kind' => ['nullable', 'in:plan,addon,all'], 'q' => ['nullable', 'string', 'max:60'], 'codes' => ['nullable', 'array'], 'codes.*' => ['string', 'max:40']]);
        $f['kind'] ??= 'plan';
        $plans = Plan::query()
            ->when(($f['status'] ?? 'all') !== 'all', fn ($q) => $q->where('status', $f['status']))
            ->when(($f['kind'] ?? 'all') !== 'all', fn ($q) => $q->where('kind', $f['kind']))
            ->when(! empty($f['codes']), fn ($q) => $q->whereIn('code', $f['codes']))   // Bulk edit selected: only the ticked ones
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('code', 'like', "%{$v}%")->orWhere('name', 'like', "%{$v}%")))
            ->orderBy('kind')->orderBy('display_order')->orderBy('code')->get()
            ->filter(fn (Plan $p) => empty($f['network']) || in_array($f['network'], $p->networks ?? [], true))->values();
        if ($request->isMethod('post')) {
            $data = $request->validate(['rows' => ['required', 'array'], 'existing_lines' => ['required', 'in:next_renewal,immediate'],
                'reason' => ['required', 'string', 'min:5', 'max:255']]);
            $r = $grid->save(Plan::whereIn('code', array_keys($data['rows']))->get(), $data['rows'], $data['existing_lines'],
                $request->user()->name.' <'.$request->user()->email.'>', $data['reason'].' (grid)');
            $back = redirect()->route('staff.plans.grid', array_filter($f, fn ($x) => $x !== null && $x !== [] && $x !== 'all'));
            $msg = count($r['saved']) ? 'Saved: '.implode('; ', $r['saved']).'.' : 'Nothing changed.';
            $back = $back->with('ok', $msg);

            return $r['skipped'] ? $back->withErrors(['grid' => 'Not saved: '.implode(' | ', $r['skipped'])]) : $back;
        }

        return view('staff.plans.grid', ['plans' => $plans, 'grid' => $grid, 'f' => $f + ['status' => 'all']]);
    }

    public function form(?Plan $plan = null): View
    {
        return view('staff.plans.form', [
            'plan' => $plan ?? new Plan(['plan_type' => 'talk_text_data', 'service_type' => 'prepaid', 'account_type' => 'single',
                'group' => 'regular', 'display_order' => 100, 'max_lines' => 1, 'networks' => ['tmo'], 'cycle_type' => 'days',
                'cycle_days' => 30, 'channels' => ['portal'], 'in_activation_wizard' => true, 'esim_allowed' => true,
                'physical_allowed' => true, 'auto_renew_allowed' => true, 'autopay_allowed' => true, 'notifications' => true,
                'advance_months_max' => 1, 'advance_discount_pct' => 0, 'regulatory_fee' => true]),
            'others' => Plan::when($plan, fn ($q) => $q->where('id', '!=', $plan->id))->where('status', '!=', 'retired')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(PlanForm::rules());
        $plan = $this->plans->create(PlanForm::data($request), self::by($request), $request->input('reason'));

        return redirect()->route('staff.plans.show', $plan)->with('ok', "Plan {$plan->code} created as a draft. Next: set its price and carrier.");
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        $request->validate(PlanForm::rules($plan));
        try {
            $diff = $this->plans->update($plan, PlanForm::data($request), self::by($request), $request->input('reason'));
        } catch (InvalidArgumentException $e) {
            self::fail($e, 'fallback_plan_id');
        }

        return redirect()->route('staff.plans.show', $plan)->with('ok', $diff ? count($diff).' field(s) changed.' : 'Nothing changed.');
    }

    public function price(Request $request, Plan $plan): RedirectResponse
    {
        $d = $request->validate([
            'price' => ['required', 'numeric', 'min:0', 'max:100000'], 'activation_fee' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'sim_fee' => ['nullable', 'numeric', 'min:0', 'max:100000'], 'first_line' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'extra_line' => ['nullable', 'numeric', 'min:0', 'max:100000'], 'effective_from' => ['nullable', 'date'],
            'existing_lines' => ['required', 'in:immediate,next_renewal'], 'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        try {
            $this->plans->setPrice($plan, [
                'price' => PlanForm::cents($d['price']), 'activation_fee' => PlanForm::cents($d['activation_fee'] ?? null),
                'sim_fee' => PlanForm::cents($d['sim_fee'] ?? null), 'first_line' => PlanForm::centsOrNull($d['first_line'] ?? null),
                'extra_line' => PlanForm::centsOrNull($d['extra_line'] ?? null),
            ], ! empty($d['effective_from']) ? Carbon::parse($d['effective_from']) : null, $d['existing_lines'], self::by($request), $d['reason']);
        } catch (InvalidArgumentException $e) {
            self::fail($e, 'effective_from');
        }

        return back()->with('ok', 'Price set.');
    }

    public function statePrice(Request $request, Plan $plan): RedirectResponse
    {
        $d = $request->validate([
            'state' => ['required', 'string', 'size:2'], 'price' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'activation_fee' => ['nullable', 'numeric', 'min:0', 'max:100000'], 'sim_fee' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'effective_from' => ['nullable', 'date'], 'end' => ['nullable', 'boolean'], 'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        try {
            if ($request->boolean('end')) {
                $n = $this->plans->endStatePrice($plan, $d['state'], self::by($request), $d['reason']);

                return back()->with('ok', $n ? "State price for {$d['state']} ended." : 'No state price to end.');
            }
            if (! isset($d['price']) || $d['price'] === '') {
                throw new InvalidArgumentException('Enter the price for this state.');
            }
            $this->plans->setStatePrice($plan, $d['state'], ['price' => PlanForm::cents($d['price']),
                'activation_fee' => PlanForm::centsOrNull($d['activation_fee'] ?? null), 'sim_fee' => PlanForm::centsOrNull($d['sim_fee'] ?? null)],
                ! empty($d['effective_from']) ? Carbon::parse($d['effective_from']) : null, self::by($request), $d['reason']);
        } catch (InvalidArgumentException $e) {
            self::fail($e, 'state');
        }

        return back()->with('ok', 'State price for '.strtoupper($d['state']).' set.');
    }

    /** Bundle a top-up in the plan (given free with it: a bundled top-up). */
    public function link(Request $request, Plan $plan): RedirectResponse
    {
        $d = $request->validate(['addon' => ['required', 'string', 'max:40'], 'given' => ['required', 'in:'.implode(',', array_keys(Plan::LINK_GIVEN))],
            'reason' => ['required', 'string', 'min:5', 'max:255']]);
        $addon = Plan::where('code', $d['addon'])->where('kind', 'addon')->firstOrFail();
        $this->plans->linkAddon($plan, $addon, $d['given'], self::by($request), $d['reason']);

        return back()->with('ok', $addon->name.' is bundled in this plan.');
    }

    public function unlink(Request $request, Plan $plan, Plan $addon): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $this->plans->unlinkAddon($plan, $addon, self::by($request), (string) $request->input('reason'));

        return back()->with('ok', $addon->name.' is no longer bundled in this plan.');
    }

    public function discounts(Request $request, Plan $plan): RedirectResponse
    {
        $request->validate(['discount' => ['nullable', 'array'], 'discount.*' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'reason' => ['required', 'string', 'min:5', 'max:255']]);
        $d = [];
        foreach ((array) $request->input('discount', []) as $count => $dollars) {
            if ((int) $count >= 2 && $dollars !== null && $dollars !== '') {
                $d[(int) $count] = PlanForm::cents($dollars);
            }
        }
        $this->plans->setLineDiscounts($plan, $d, self::by($request), $request->input('reason'));

        return back()->with('ok', 'Multi-line discounts saved.');
    }

    public function mapping(Request $request, Plan $plan): RedirectResponse
    {
        $d = $request->validate([
            'carrier_plan_id' => ['required', 'integer', 'exists:carrier_plans,id'], 'billing_code' => ['nullable', 'string', 'max:40'],
            'features' => ['nullable', 'string', 'max:255'], 'esim_route' => ['nullable', 'boolean'],
            'publish_status' => ['required', 'in:not_published,published,failed,manual'], 'notes' => ['nullable', 'string', 'max:255'],
            'effective_from' => ['nullable', 'date'], 'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        try {
            $this->plans->addMapping($plan, CarrierPlan::findOrFail($d['carrier_plan_id']), [
                'billing_code' => $d['billing_code'] ?? null,
                'features' => array_map('trim', explode(',', (string) ($d['features'] ?? ''))),
                'esim_route' => $request->boolean('esim_route'), 'publish_status' => $d['publish_status'],
                'notes' => $d['notes'] ?? null, 'effective_from' => $d['effective_from'] ?? null,
            ], self::by($request), $d['reason']);
        } catch (InvalidArgumentException $e) {
            self::fail($e, 'carrier_plan_id');
        }

        return back()->with('ok', 'Carrier mapping added.');
    }

    public function endMapping(Request $request, Plan $plan, PlanCarrierMapping $mapping): RedirectResponse
    {
        abort_if($mapping->plan_id !== $plan->id, 404);
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $this->plans->endMapping($mapping, self::by($request), $request->input('reason'));

        return back()->with('ok', 'Mapping ended.');
    }

    public function status(Request $request, Plan $plan): RedirectResponse
    {
        $d = $request->validate(['status' => ['required', 'in:draft,active,hidden,retired'], 'reason' => ['required', 'string', 'min:5', 'max:255']]);
        try {
            $this->plans->setStatus($plan, $d['status'], self::by($request), $d['reason']);
        } catch (InvalidArgumentException $e) {
            self::fail($e, 'status');
        }

        return back()->with('ok', "Plan is now {$d['status']}.");
    }

    public function clone(Request $request, Plan $plan): RedirectResponse
    {
        $d = $request->validate(['new_code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]+$/', 'unique:plans,code'],
            'reason' => ['required', 'string', 'min:5', 'max:255']]);
        $copy = $this->plans->clone($plan, strtoupper($d['new_code']), self::by($request), $d['reason']);

        return redirect()->route('staff.plans.show', $copy)->with('ok', "Copied from {$plan->code} as a draft.");
    }
}
