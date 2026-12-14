@extends('layouts.staff')
@section('title', $line->number())
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
        $manager = auth()->user()->hasRole('csr_manager');   // line changes: CSR Manager and admin
        $suspendPlan = (string) $line->carrier->setting('suspend_plan');
        $grace = $line->plan->lifecycle()['grace_days']['value'];
    @endphp
    <x-head :title="$line->number()" :status="$line->status" :back="route('staff.lines')" back-label="Lines">
        <x-slot:meta>@if ($line->customer)<span>Customer <a href="{{ route('staff.customers.show', $line->customer) }}"><b>{{ $line->customer->name() }}</b></a> <span class="code">{{ $line->customer->accountLabel() }}</span></span>@endif<span>SIM <b class="code">{{ $line->iccid }}</b></span><span>Carrier <b>{{ $line->carrier->name }}</b></span>@if ($line->label)<span>Label <b>{{ $line->label }}</b></span>@endif</x-slot:meta>
    </x-head>
    @if ($errors->any())<div class="msg bad">{{ $errors->first() }}</div>@endif
    @if ($line->attention)<div class="msg {{ str_starts_with($line->attention, 'Urgent') ? 'bad' : 'warn' }}">{{ $line->attention }}</div>@endif

    @if ($line->portIn)
        @php
            $port = $line->portIn;
            $pb = (array) $port->billing;
        @endphp
        <x-section title="Port-in" :lead="$port->open() ? 'The number is moving from the old carrier. Checked every 15 minutes; the line activates when the port completes. Cancelled automatically after 30 days.' : null">
            <x-slot:actions>{!! Fmt::badge(match ($port->status) { 'completed' => 'ok', 'resolution_required', 'failed' => 'bad', 'cancelled' => 'neutral', default => 'warn' }, \App\Models\PortIn::LABELS[$port->status] ?? $port->status) !!}</x-slot:actions>
            <x-facts cols="2" :items="[
                'Number' => $port->number(),
                'Carrier says' => $port->carrier_status ?: '–',
                'Account holder' => $port->first_name.' '.$port->last_name,
                'Billing address (old account)' => implode(', ', array_filter([$pb['street1'] ?? '', $pb['street2'] ?? '', $pb['city'] ?? '', trim(($pb['state'] ?? '').' '.($pb['zip'] ?? ''))])),
                'Authorized by' => $port->authorized_by,
                'Started' => Fmt::dateTime($port->created_at).' by '.\Illuminate\Support\Str::before($port->created_by, ' <'),
                'Last checked' => $port->last_checked_at ? Fmt::dateTime($port->last_checked_at).' ('.$port->checks.' checks)' : 'Not yet',
                'Finished' => $port->completed_at ? Fmt::dateTime($port->completed_at) : ($port->cancelled_at ? Fmt::dateTime($port->cancelled_at).' (cancelled)' : '–'),
            ]" />
            @if ($port->open())
                <div class="inline-form" style="margin-top:14px;flex-wrap:wrap;gap:8px">
                    <form method="post" action="{{ route('staff.lines.port.check', $line) }}">@csrf<button class="btn sm" type="submit">Check now</button></form>
                    @if ($admin)
                        <form method="post" action="{{ route('staff.lines.port.cancel', $line) }}" class="inline-form" data-confirm="Cancel this port-in? The number stays with the old carrier.">@csrf
                            <input type="text" name="reason" placeholder="Reason" required minlength="3" maxlength="200" aria-label="Reason">
                            <button class="btn ghost sm" type="submit">Cancel port-in</button></form>
                    @endif
                </div>
                @if ($admin)
                    <details class="edit-block" style="margin-top:14px" @if ($port->status === 'resolution_required') open @endif>
                        <summary class="edit-summary">Fix the port-in</summary>
                        <p class="hint">Correct what the old carrier refused and send it again. Leave the account number and PIN empty to keep the ones already sent.</p>
                        <form method="post" action="{{ route('staff.lines.port.fix', $line) }}" autocomplete="off">
                            @csrf
                            <div class="form-grid">
                                <div class="field"><label for="f-account">Account number (new)</label><input id="f-account" type="text" name="port_account" maxlength="30">@error('port_account')<div class="err">{{ $message }}</div>@enderror</div>
                                <div class="field"><label for="f-pin">PIN / passcode (new)</label><input id="f-pin" type="password" name="port_pin" maxlength="20" autocomplete="new-password"></div>
                                <div class="field"><label for="f-first">First name</label><input id="f-first" type="text" name="port_first_name" value="{{ old('port_first_name', $port->first_name) }}" maxlength="60" required>@error('port_first_name')<div class="err">{{ $message }}</div>@enderror</div>
                                <div class="field"><label for="f-last">Last name</label><input id="f-last" type="text" name="port_last_name" value="{{ old('port_last_name', $port->last_name) }}" maxlength="60" required></div>
                                <div class="field span2"><label for="f-street1">Billing street</label><input id="f-street1" type="text" name="port_street1" value="{{ old('port_street1', $pb['street1'] ?? '') }}" maxlength="100" required></div>
                                <div class="field"><label for="f-street2">Apt, suite</label><input id="f-street2" type="text" name="port_street2" value="{{ old('port_street2', $pb['street2'] ?? '') }}" maxlength="100"></div>
                                <div class="field"><label for="f-city">City</label><input id="f-city" type="text" name="port_city" value="{{ old('port_city', $pb['city'] ?? '') }}" maxlength="60" required></div>
                                <div class="field"><label for="f-state">State</label><select id="f-state" name="port_state" required>@foreach (\App\Customers\CustomerForm::STATES as $st)<option value="{{ $st }}" @selected(old('port_state', $pb['state'] ?? '') === $st)>{{ $st }}</option>@endforeach</select></div>
                                <div class="field"><label for="f-zip">ZIP code</label><input id="f-zip" type="text" inputmode="numeric" name="port_zip" value="{{ old('port_zip', $pb['zip'] ?? '') }}" maxlength="5" required></div>
                                <div class="field"><label for="f-auth">Authorized by</label><input id="f-auth" type="text" name="port_authorized_by" value="{{ old('port_authorized_by', $port->authorized_by) }}" maxlength="120"></div>
                            </div>
                            <div class="form-foot"><button class="btn" type="submit">Send the corrected port-in</button></div>
                        </form>
                    </details>
                @endif
            @endif
        </x-section>
    @endif

    @if (\App\Inventory\EsimQr::isEsim($line) && ! in_array($line->status, ['failed', 'deactivated'], true))
        <x-section title="eSIM" lead="The QR the customer scans to install the eSIM. Each look is recorded with who and why.">
            <form method="post" action="{{ route('staff.lines.esim', $line) }}" target="_blank" class="inline-form">
                @csrf
                <input type="text" name="reason" required minlength="5" maxlength="200" placeholder="Why (e.g. customer reinstalling the eSIM)" aria-label="Why the QR is needed" style="min-width:320px">
                <button class="btn" type="submit">Show eSIM QR</button>
            </form>
        </x-section>
    @endif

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

    @if ($manager && in_array($line->status, ['pending_payment', 'active', 'hotlined', 'suspended'], true))
        <x-section title="Top up" :lead="$line->status === 'pending_payment'
            ? 'The payment is added to the account wallet and the period is taken from it. The line waits on the activation plan: the top-up moves it to the plan (the plan period starts today), then the hotline comes off.'
            : ($line->status === 'suspended'
            ? 'The payment is added to the account wallet and the period is taken from it. Returning: the billing code goes back first and must be confirmed, then the plan, then the hotline comes off. The same plan gets back the home code; another plan gets that plan\'s code.'
            : 'The payment is added to the account wallet and the period is taken from it. The same plan renews it; another plan changes the plan (and the billing code to that plan\'s code) from today.'.($line->status === 'hotlined' ? ' The customer\'s suspension stays on.' : ''))">
            <form method="post" action="{{ route('staff.lines.top-up', $line) }}" class="inline-form">
                @csrf
                <select name="plan" aria-label="Plan">@foreach ($plans as $p)<option value="{{ $p->id }}" @selected($p->id === $line->plan_id)>{{ $p->name }}{{ $p->id === $line->plan_id ? ' (same plan)' : '' }}</option>@endforeach</select>
                <select name="method" aria-label="Paid by"><option value="cash">Cash</option><option value="card">Card at the store</option><option value="other">Other</option></select>
                <span class="hint">Wallet {{ Fmt::money((int) $line->customer?->wallet_cents) }}; only what it is short of is taken as a payment.</span>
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
        @if ($admin && (in_array($line->status, ['active', 'hotlined'], true) || ($line->status === 'suspended' && $line->attention)))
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

    @if ($manager && ! $line->byTelgoo5())
        @include('staff.lines._changes', ['l' => $line])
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

    @if (in_array($line->carrier?->code, (array) config('services.networkip.carriers', ['pwg']), true) && ! $line->byTelgoo5())
        @php
            $ild = $line->ildAccount;
            $ildTopups = \App\Models\Plan::where('kind', 'addon')->where('addon_type', 'ild')->where('status', 'active')->whereNotNull('ild_kind')->orderBy('display_order')->get();
        @endphp
        <x-section title="International calling" lead="NetworkIP: every line has a PIN, linked to its phone number (re-linked when the number changes).">
            <x-facts :items="[
                'PIN' => $ild?->pin ? 'Set (…'.substr((string) $ild->pin, -4).')' : 'Not created yet',
                'Linked number' => $ild?->registered_msisdn ?: '–',
                'Status' => $ild ? ucfirst($ild->status).($ild->last_error ? ': '.$ild->last_error : '') : (config('services.networkip.enabled') ? 'Waiting' : 'NetworkIP is off (Settings > Integrations)'),
            ]" />
            <form method="post" action="{{ route('staff.lines.ild.ensure', $line) }}" style="margin-top:10px">@csrf<button class="btn ghost" type="submit">Create / re-link now</button></form>
            @if ($manager && $ildTopups->isNotEmpty() && $ild?->status === 'active')
                <form method="post" action="{{ route('staff.lines.ild.top-up', $line) }}" data-confirm="Give this international calling top-up?" style="margin-top:12px">
                    @csrf
                    <div class="inline-form" style="flex-wrap:wrap;gap:8px">
                        <select name="addon" aria-label="Top-up">@foreach ($ildTopups as $a)<option value="{{ $a->code }}">{{ $a->name }} ({{ \App\Models\Plan::ILD_KINDS[$a->ild_kind] ?? $a->ild_kind }})</option>@endforeach</select>
                        <select name="free" aria-label="Paid or free"><option value="0">Paid (money taken)</option><option value="1">Free (skip payment)</option></select>
                        <input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">
                        <button class="btn" type="submit">Give top-up</button>
                    </div>
                </form>
            @endif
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
