<?php

namespace App\Http\Controllers\Staff;

use App\Models\Carrier;
use App\Models\CarrierBillingCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** A carrier's billing codes (PWG cost plans): wholesale rate and rules per line. View: csr; changes: admin. */
class BillingCodeController
{
    public function index(Carrier $carrier): View
    {
        return view('staff.carriers.billing-codes', [
            'carrier' => $carrier,
            'codes' => $carrier->billingCodes()->with(['costs', 'plans'])->orderByRaw("case status when 'live' then 0 else 1 end")->orderBy('code')->get(),
        ]);
    }

    public function show(Request $request, Carrier $carrier, CarrierBillingCode $code): View
    {
        abort_if($code->carrier_id !== $carrier->id, 404);
        $use = $request->validate(['minutes' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'texts' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'mb' => ['nullable', 'integer', 'min:0', 'max:10000000']]);
        $estimate = $request->hasAny(['minutes', 'texts', 'mb'])
            ? $code->estimate((int) ($use['minutes'] ?? 0), (int) ($use['texts'] ?? 0), (int) ($use['mb'] ?? 0)) : null;

        return view('staff.carriers.billing-code', ['carrier' => $carrier, 'code' => $code->load(['costs', 'plans']), 'use' => $use, 'estimate' => $estimate]);
    }

    public function save(Request $request, Carrier $carrier, ?CarrierBillingCode $code = null): RedirectResponse
    {
        abort_if($code && $code->carrier_id !== $carrier->id, 404);
        $request->merge(['code' => strtoupper(trim((string) $request->input('code', $code?->code)))]);
        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Z0-9_-]{1,40}$/', Rule::unique('carrier_billing_codes')->where('carrier_id', $carrier->id)->ignore($code?->id)],
            'name' => ['required', 'string', 'max:100'],
            'status' => ['required', Rule::in(CarrierBillingCode::STATUSES)],
            'rules' => ['nullable', 'string', 'max:5000'],
            'monthly' => [$code ? 'nullable' : 'required', 'numeric', 'min:0', 'max:100000'],
            'talk_mode' => ['nullable', Rule::in(array_keys(CarrierBillingCode::MODES))],
            'text_mode' => ['nullable', Rule::in(array_keys(CarrierBillingCode::MODES))],
            'data_mode' => ['nullable', Rule::in(array_keys(CarrierBillingCode::MODES))],
            'talk_included' => ['nullable', 'required_if:talk_mode,included', 'integer', 'min:0', 'max:100000000'],
            'text_included' => ['nullable', 'required_if:text_mode,included', 'integer', 'min:0', 'max:100000000'],
            'data_included' => ['nullable', 'required_if:data_mode,included', 'integer', 'min:0', 'max:100000000'],
            'shared_units' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'shared_overage' => ['nullable', 'numeric', 'min:0', 'max:100'], 'rate_minute' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'rate_text' => ['nullable', 'numeric', 'min:0', 'max:100'], 'rate_mb' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'min_arpu' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ]);
        $micros = fn ($k) => $request->filled($k) ? (int) round(((float) $request->input($k)) * 1_000_000) : null;
        if (in_array('shared', [$data['talk_mode'] ?? null, $data['text_mode'] ?? null, $data['data_mode'] ?? null], true) && ! isset($data['shared_units'])) {
            return back()->withInput()->withErrors(['shared_units' => 'Enter the shared allowance: a service is set to use it.']);
        }
        $ruleFields = $request->has('talk_mode') ? [
            'pooled' => $request->boolean('pooled'),
            'talk_mode' => $data['talk_mode'] ?? null, 'talk_included' => $data['talk_included'] ?? null,
            'text_mode' => $data['text_mode'] ?? null, 'text_included' => $data['text_included'] ?? null,
            'data_mode' => $data['data_mode'] ?? null, 'data_included' => $data['data_included'] ?? null,
            'shared_units' => $data['shared_units'] ?? null, 'shared_overage_micros' => $micros('shared_overage'), 'rate_minute_micros' => $micros('rate_minute'), 'rate_text_micros' => $micros('rate_text'),
            'rate_mb_micros' => $micros('rate_mb'), 'min_arpu_cents' => $request->filled('min_arpu') ? (int) round(((float) $data['min_arpu']) * 100) : null,
        ] : [];
        if ($code && $data['status'] === 'retired' && ($used = $code->plans()->where('status', '!=', 'retired')->pluck('code')->all())) {
            return back()->withErrors(['status' => "{$code->code} is the billing code of plan(s) ".implode(', ', $used).': give them another code first.']);
        }
        $code ??= new CarrierBillingCode(['carrier_id' => $carrier->id]);
        $code->fill(['code' => $data['code'], 'name' => $data['name'], 'status' => $data['status'], 'rules' => $data['rules'] ?? null] + $ruleFields)->save();
        if (isset($data['monthly']) && $data['monthly'] !== null && $code->costOn() !== (int) round($data['monthly'] * 100)) {
            $code->setCost((int) round($data['monthly'] * 100), now()->toDateString(), $this->by($request));
        }

        return back()->with('ok', "Billing code {$code->code} saved.");
    }

    public function cost(Request $request, Carrier $carrier, CarrierBillingCode $code): RedirectResponse
    {
        abort_if($code->carrier_id !== $carrier->id, 404);
        $data = $request->validate([
            'monthly' => ['required', 'numeric', 'min:0', 'max:100000'],
            'effective_from' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $code->setCost((int) round($data['monthly'] * 100), date('Y-m-d', strtotime($data['effective_from'])), $this->by($request), $data['note'] ?? null);

        return back()->with('ok', "Rate of {$code->code} set from {$data['effective_from']}.");
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
