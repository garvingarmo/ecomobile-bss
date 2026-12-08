@extends('layouts.staff')
@section('title', $line->number())
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
        $suspendPlan = (string) $line->carrier->setting('suspend_plan');
        $grace = $line->plan->lifecycle()['grace_days']['value'];
    @endphp
    <x-head :title="$line->number()" :status="$line->status" :back="route('staff.lines')" back-label="Lines">
        <x-slot:meta>@if ($line->customer)<span>Customer <a href="{{ route('staff.customers.show', $line->customer) }}"><b>{{ $line->customer->name() }}</b></a> <span class="code">{{ $line->customer->accountLabel() }}</span></span>@endif<span>SIM <b class="code">{{ $line->iccid }}</b></span><span>Carrier <b>{{ $line->carrier->name }}</b></span>@if ($line->label)<span>Label <b>{{ $line->label }}</b></span>@endif</x-slot:meta>
    </x-head>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif
    @if ($line->attention)<div class="msg {{ str_starts_with($line->attention, 'Urgent') ? 'bad' : 'warn' }}">{{ $line->attention }}</div>@endif

    <x-section title="Line">
        <x-facts cols="2" :items="[
            'Plan (paid for)' => $line->plan->name.' · '.$line->plan->code,
            'Plan at the carrier' => ($line->carrierPlan?->code ?? '–').($line->carrierPlan && $line->carrierPlan->code === $suspendPlan ? ' (suspend plan)' : ($line->carrierPlan ? ' · '.$line->carrierPlan->name : '')),
            'Billing code now' => $line->billingCode?->code ?? '–',
            'Home billing code' => ($line->homeBillingCode?->code ?? '–').' (comes back on a top-up of the same plan)',
            'Paid through' => $line->paid_through ? Fmt::dateTime($line->paid_through) : '–',
            'Hotlined' => $line->hotlined ? 'Yes' : 'No',
            'Suspended since' => $line->suspended_at ? Fmt::dateTime($line->suspended_at).' · grace '.$grace.' days' : '–',
            'Phone IMEI' => $line->imei ?? '–',
            'Activated' => $line->activated_at ? Fmt::dateTime($line->activated_at) : '–',
        ]" />
    </x-section>

    @if ($admin && in_array($line->status, ['pending_payment', 'active', 'hotlined', 'suspended'], true))
        <x-section title="Top up" :lead="$line->status === 'pending_payment'
            ? 'Payment is taken in the portal. The line waits on the activation plan: the top-up moves it to the plan (the plan period starts today), then the hotline comes off.'
            : ($line->status === 'suspended'
            ? 'Payment is taken in the portal. Returning: the billing code goes back first and must be confirmed, then the plan, then the hotline comes off. The same plan gets back the home code; another plan gets that plan\'s code.'
            : 'Payment is taken in the portal. The same plan renews it; another plan changes the plan (and the billing code to that plan\'s code) from today.'.($line->status === 'hotlined' ? ' The customer\'s suspension stays on.' : ''))">
            <form method="post" action="{{ route('staff.lines.top-up', $line) }}" class="inline-form">
                @csrf
                <select name="plan" aria-label="Plan">@foreach ($plans as $p)<option value="{{ $p->id }}" @selected($p->id === $line->plan_id)>{{ $p->name }}{{ $p->id === $line->plan_id ? ' (same plan)' : '' }}</option>@endforeach</select>
                <button class="btn" type="submit">{{ match ($line->status) { 'suspended' => 'Top up and restore', 'pending_payment' => 'Top up and start the plan', default => 'Top up' } }}</button>
            </form>
        </x-section>
        @if ($line->status === 'active')
            <x-section title="Suspend" lead="At the customer's request, e.g. a lost or stolen phone: the line is hotlined. The plan, balances, renewals and payments carry on.">
                <form method="post" action="{{ route('staff.lines.suspend', $line) }}" class="inline-form" data-confirm="Suspend this line (hotline)?">
                    @csrf
                    <select name="reason" aria-label="Reason" required><option value="">Reason…</option>@foreach (\App\Lines\LineService::HOTLINE_REASONS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                    <button class="btn ghost" type="submit">Suspend line</button>
                </form>
            </x-section>
        @elseif ($line->status === 'hotlined')
            <x-section title="Suspended by request" lead="The line is hotlined at the customer's request. The plan and renewals carry on.">
                <form method="post" action="{{ route('staff.lines.unsuspend', $line) }}" data-confirm="Remove the hotline?">
                    @csrf
                    <button class="btn" type="submit">Remove hotline</button>
                </form>
            </x-section>
        @endif
        @if (in_array($line->status, ['active', 'hotlined'], true))
            @php
                $e911 = app(\App\Lines\LineService::class)->lineE911($line);
            @endphp
            <x-section title="Wi-Fi Calling" :lead="'Needs an E911 address: where the customer is when calling 911 over Wi-Fi. It is added with each plan when the plan has it.'">
                <x-facts cols="2" :items="[
                    'Wi-Fi Calling' => $line->wifi_calling ? Fmt::badge($line->wifi_calling === 'on' ? 'ok' : 'neutral', $line->wifi_calling === 'on' ? 'On' : 'Off') : 'Not known (Check at the carrier)',
                    'E911 address' => $line->e911Text() ?? (($e911 ? $line->customer->address().' (service address)' : 'none')),
                ]" />
                <div class="inline-form" style="margin-top:14px;flex-wrap:wrap;gap:8px">
                    @foreach (['add' => 'Add Wi-Fi Calling', 'remove' => 'Remove Wi-Fi Calling', 'check' => 'Check at '.$line->carrier->name] as $act => $label)
                        <form method="post" action="{{ route('staff.lines.wifi-calling', $line) }}" @if ($act === 'remove') data-confirm="Remove Wi-Fi Calling from this line?" @endif>
                            @csrf<input type="hidden" name="action" value="{{ $act }}">
                            <button class="btn {{ $act === 'add' ? '' : 'ghost' }} sm" type="submit" @disabled($act === 'add' && ! $e911)>{{ $label }}</button>
                        </form>
                    @endforeach
                </div>
                <details class="edit-block" style="margin-top:14px">
                    <summary class="edit-summary">Update the E911 address</summary>
                    <form method="post" action="{{ route('staff.lines.wifi-calling', $line) }}">
                        @csrf<input type="hidden" name="action" value="update">
                        <div class="form-grid">
                            <div class="field span2"><label for="e-street1">Street</label><input id="e-street1" type="text" name="street1" value="{{ old('street1', $e911?->street1) }}" maxlength="100" required>@error('street1')<div class="err">{{ $message }}</div>@enderror</div>
                            <div class="field"><label for="e-street2">Apt, suite (optional)</label><input id="e-street2" type="text" name="street2" value="{{ old('street2', $e911?->street2) }}" maxlength="100"></div>
                            <div class="field"><label for="e-city">City</label><input id="e-city" type="text" name="city" value="{{ old('city', $e911?->city) }}" maxlength="60" required></div>
                            <div class="field"><label for="e-state">State</label><select id="e-state" name="state" required><option value=""></option>@foreach (\App\Customers\CustomerForm::STATES as $st)<option value="{{ $st }}" @selected(old('state', $e911?->state) === $st)>{{ $st }}</option>@endforeach</select></div>
                            <div class="field"><label for="e-zip">ZIP code</label><input id="e-zip" type="text" inputmode="numeric" name="zip" value="{{ old('zip', $e911?->zip) }}" maxlength="5" required>@error('zip')<div class="err">{{ $message }}</div>@enderror</div>
                            @if ($errors->has('street1') || old('address_as_entered'))<div class="field span2"><label class="check"><input type="checkbox" name="address_as_entered" value="1" @checked(old('address_as_entered'))> Use the address as entered (USPS does not know it; the carrier may refuse it)</label></div>@endif
                        </div>
                        <div class="form-foot"><button class="btn" type="submit">Update E911 address</button></div>
                    </form>
                </details>
            </x-section>
        @endif
        @if (in_array($line->status, ['active', 'hotlined'], true) || ($line->status === 'suspended' && $line->attention))
            <details class="section edit-block" style="padding:0 18px">
                <summary class="edit-summary">Non-payment suspension (for testing)</summary>
                <p class="hint">Normally automatic: when the plan expires unpaid, the line moves to {{ $line->carrier->name }} plan {{ $suspendPlan ?: '(not set)' }}, hotlined; the customer keeps {{ $line->plan->name }} and a top-up brings it back.</p>
                <form method="post" action="{{ route('staff.lines.suspend-unpaid', $line) }}" data-confirm="Suspend this line for non-payment now (suspend plan)?" style="padding-bottom:16px">
                    @csrf
                    <button class="btn ghost" type="submit" @disabled($suspendPlan === '')>{{ $line->status === 'suspended' ? 'Retry' : 'Suspend for non-payment now' }}</button>
                </form>
            </details>
        @endif
    @endif

    @if ($admin && $line->msisdn === null && $line->status === 'active')
        <x-section title="Phone number" lead="The carrier did not send the number at activation. Enter it from the call log or the carrier's portal.">
            <form method="post" action="{{ route('staff.lines.number', $line) }}" class="inline-form">
                @csrf
                <input type="text" inputmode="numeric" name="msisdn" maxlength="14" placeholder="10 digits" aria-label="Phone number" required>
                <button class="btn" type="submit">Save</button>
            </form>
        </x-section>
    @endif

    <x-section title="History" lead="Every step, with the carrier's answer. Calls are also in the call log." flush>
        @if ($line->events->isEmpty())
            <p class="empty">Nothing yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>When</th><th>What</th><th>Detail</th><th>By</th></tr></thead>
                <tbody>
                @foreach ($line->events as $e)
                    <tr>
                        <td>{{ Fmt::dateTime($e->created_at) }}</td>
                        <td class="wrap">@if ($e->event === 'step_failed' || $e->event === 'alert')<span class="badge bad">{{ $e->event === 'alert' ? 'Alert' : 'Failed' }}</span> @endif{{ $e->summary }}</td>
                        <td class="wrap code">{{ collect($e->detail ?? [])->map(fn ($v, $k) => Fmt::label($k).': '.(is_scalar($v) ? $v : json_encode($v)))->implode(' · ') }}</td>
                        <td class="wrap">{{ \Illuminate\Support\Str::before($e->by, ' <') }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </x-section>
@endsection
