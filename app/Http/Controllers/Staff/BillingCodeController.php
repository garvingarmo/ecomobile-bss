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
            'codes' => $carrier->billingCodes()->with('costs')->orderByRaw("case status when 'live' then 0 else 1 end")->orderBy('code')->get(),
        ]);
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
        ]);
        if ($code?->is_default && $data['status'] === 'retired') {
            return back()->withErrors(['status' => 'This is the default for new lines: choose another default first.']);
        }
        $code ??= new CarrierBillingCode(['carrier_id' => $carrier->id]);
        $code->fill(['code' => $data['code'], 'name' => $data['name'], 'status' => $data['status'], 'rules' => $data['rules'] ?? null])->save();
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

    public function makeDefault(Carrier $carrier, CarrierBillingCode $code): RedirectResponse
    {
        abort_if($code->carrier_id !== $carrier->id, 404);
        if ($code->status !== 'live') {
            return back()->withErrors(['default' => 'A retired code cannot be the default.']);
        }
        $code->makeDefault();

        return back()->with('ok', "{$code->code} is now the default for new lines.");
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
