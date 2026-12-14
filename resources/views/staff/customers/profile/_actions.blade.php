{{--
    Line actions, the same cards for every line (owner, Dec 9 2026): a line flagged as run by Telgoo5 sends them to Telgoo5,
    any other line to the BSS. CSR Managers (and admins) change lines; CSR staff can ask for a SIM / eSIM swap (another admin approves).
    Expects $l (the line), $t5Line, $c, $esim. Line changes: CSR Manager and admin. BSS lines post to staff.lines.change
    (LineChangeController); SIM / eSIM swaps go through the two-person request for both kinds of line.
--}}
@php
    $manager = auth()->user()->hasRole('csr_manager');
    $n = (string) $l->msisdn;
    $inService = in_array($l->status, ['pending_payment', 'active', 'hotlined', 'suspended'], true);
    $ref = session('t5_topup_ref');
    $addons = $t5Line ? \App\Models\Plan::where('kind', 'addon')->where('status', 'active')->whereNotNull('t5_plan_code')->orderBy('display_order')->get()
        ->filter(fn ($a) => ($a->networks ?? []) === [] || array_intersect((array) $a->networks, (array) $l->carrier->networks)) : collect();
    $plans = $t5Line
        ? \App\Models\Plan::where('kind', 'plan')->where('status', 'active')->whereNotNull('t5_plan_code')->orderBy('display_order')->orderBy('name')->get()
            ->filter(fn ($p) => ($p->networks ?? []) === [] || array_intersect((array) $p->networks, (array) $l->carrier->networks))
        : \App\Http\Controllers\Staff\LineController::plans($l->carrier_id);
    $currentPlanCode = $t5Line ? ($l->t5_data['plan_code'] ?? null) : null;
    $pendingSwap = \App\Models\LineRequest::with('requester')->where('line_id', $l->id)->where('status', 'pending')->first();
    $bssReady = ! $t5Line && $n && $inService;   // a line the BSS runs, in service: changes go straight to the carrier
    $reconnectUntil = ! $t5Line && $l->status === 'deactivated' ? app(\App\Lines\LineService::class)->reconnectUntil($l) : null;
    $askCode = app(\App\Staff\TwoFactor::class)->actionCodeNeeded(auth()->user());   // Settings → Security (per role, or the person's own)
    $reasonField = '<input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">';
@endphp
<div class="full">
    <div class="sub-title" style="margin:4px 0 10px">Line actions{{ $t5Line ? ' · sent to Telgoo5' : '' }}</div>
    @if (! $inService && $t5Line)
        <div class="msg warn" style="margin:0 0 12px">This line is not in service ({{ Fmt::label($l->status) }}): Telgoo5 only takes changes on a line that is Active, Suspend or Dispatched.</div>
    @endif
    <div class="pf-grid pf-stack">
        @if ($manager)
            <x-section title="Top up" :lead="$t5Line ? 'Cash already taken: the amount goes onto the line\'s wallet (a family member\'s renewal goes to the main line).' : 'Takes the plan price from the account wallet (a payment is added first for what the wallet is short of).'">
                @if (! $inService || ($t5Line && ! $n))
                    <p class="empty" style="margin:0">This line cannot be topped up now ({{ Fmt::label($l->status) }}).</p>
                @elseif ($t5Line)
                    <form method="post" action="{{ route('staff.telgoo5.top-up') }}" autocomplete="off" data-confirm="Add this amount to {{ $l->number() }}?" class="pf-form">@csrf
                        <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="ref" value="{{ $ref }}">
                        <input type="number" name="amount" step="0.01" min="1" max="200" required placeholder="Amount $" aria-label="Amount">
                        @if ($askCode)<input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">@endif
                        {!! $reasonField !!}
                        <button class="btn" type="submit">Top up</button>
                                    </form>
                @else
                    @if ($l->status === 'pending_payment')
                        <p class="hint" style="margin:0 0 10px">Not started yet: the line is held at {{ $l->carrier->name }} until paid. The payment starts it{{ $l->carrierPlan && $l->carrierPlan->id !== optional($l->plan->activeMappings()->first(fn ($m) => $m->carrier_id === $l->carrier_id))->carrier_plan_id ? ' (plan change from '.$l->carrierPlan->code.')' : '' }}, then the hotline comes off; the plan period runs from then.</p>
                    @endif
                    <form method="post" action="{{ route('staff.lines.top-up', $l) }}" data-confirm="{{ $l->status === 'pending_payment' ? 'Take the payment and start '.$l->number().'?' : 'Renew '.$l->number().' with this plan?' }}" class="pf-form">@csrf
                        <select name="plan" aria-label="Plan">@foreach ($plans as $p)<option value="{{ $p->id }}" @selected($p->id === $l->plan_id)>{{ $p->name }}</option>@endforeach</select>
                        <select name="method" aria-label="Paid by"><option value="cash">Cash</option><option value="card">Card at the store</option><option value="other">Other</option></select>
                        <button class="btn" type="submit" data-busy="{{ $l->status === 'pending_payment' ? 'Starting…' : 'Renewing…' }}">{{ match ($l->status) { 'pending_payment' => 'Take payment and start', 'suspended' => 'Top up and restore', default => 'Top up and renew' } }}</button>
                    </form>
                @endif
            </x-section>

            @if ($t5Line)
                <x-section title="Renew / change plan" lead="Paid from the customer's wallet (top up first if it is short). Renew keeps the plan; change picks another. Starts now.">
                    @if (! $inService || ! $n)
                        <p class="empty" style="margin:0">Only a line in service.</p>
                    @elseif ($plans->isEmpty())
                        <p class="empty" style="margin:0">No BSS plan has a Telgoo5 code for this network (Plans).</p>
                    @else
                        <form method="post" action="{{ route('staff.telgoo5.plan') }}" data-confirm="Renew or change the plan of {{ $l->number() }}, paid from the wallet?" class="pf-form">@csrf
                            <input type="hidden" name="number" value="{{ $n }}">
                            <select name="renew" aria-label="Renew or change"><option value="1">Renew</option><option value="0">Change plan</option></select>
                            <select name="plan" aria-label="Plan">@foreach ($plans as $p)<option value="{{ $p->id }}" @selected($currentPlanCode !== null && (string) $p->t5_plan_code === (string) $currentPlanCode)>{{ $p->name }} · {{ Fmt::money(app(\App\Plans\PlanPricing::class)->current($p)['price'] ?? 0) }}</option>@endforeach</select>
                            {!! $reasonField !!}
                            <button class="btn" type="submit">Send</button>
                        </form>
                    @endif
                </x-section>
            @endif

            @if ($t5Line)
                <x-section title="Give a top-up" lead="Data or international calling. Paid: the money was taken. Free: payment skipped; your reason is kept.">
                    @if ($t5Line)
                        @if (in_array($l->status, ['active', 'suspended'], true) && $addons->isNotEmpty() && $n)
                            <form method="post" action="{{ route('staff.telgoo5.give-topup') }}" autocomplete="off" data-confirm="Give this top-up to {{ $l->number() }}?" class="pf-form">@csrf
                                <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="ref" value="{{ $ref }}">
                                <select name="addon" aria-label="Top-up">@foreach ($addons as $a)<option value="{{ $a->code }}">{{ $a->name }} · {{ Fmt::money(app(\App\Plans\PlanPricing::class)->current($a)['price'] ?? 0) }}</option>@endforeach</select>
                                <select name="free" aria-label="Paid or free"><option value="0">Paid (money taken)</option><option value="1">Free (skip payment)</option></select>
                                @if ($askCode)<input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">@endif
                                {!! $reasonField !!}
                                <button class="btn" type="submit">Give top-up</button>
                            </form>
                        @else
                            <p class="empty" style="margin:0">{{ $addons->isEmpty() ? 'No top-ups for this network in the BSS.' : 'A top-up needs an active line.' }}</p>
                        @endif
                    @endif
                </x-section>
            @else
                @include('staff.lines._ild', ['line' => $l])
            @endif

            @if ($t5Line)
            <x-section title="Wi-Fi Calling" :lead="$t5Line ? 'ON is sent OFF then ON, with the service address as the 911 address.' : 'At the carrier, with the 911 address.'">
                    @if ($t5Line)
                        <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Change Wi-Fi Calling on {{ $l->number() }}?" class="pf-form">@csrf
                            <input type="hidden" name="number" value="{{ $n }}">
                            <select name="change" aria-label="Wi-Fi Calling"><option value="wifi_on">Turn on</option><option value="wifi_off">Turn off</option></select>
                            {!! $reasonField !!}
                            <button class="btn ghost" type="submit">Save</button>
                        </form>
                    @endif
                </x-section>
            @else
                @include('staff.lines._wifi', ['line' => $l])
            @endif

            @if ($bssReady)
                <x-section id="lc-balance" title="Adjust balance" lead="Adds or removes talk minutes, texts or data on the plan running at the carrier, or changes the plan's expiry. Authenticator code needed (unless switched off in Settings → Security).">
                    <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Change the balance of {{ $l->number() }} at {{ $l->carrier->name }}?" data-busy="Sending…" class="pf-form">@csrf
                        <input type="hidden" name="change" value="adjust">
                        <select name="direction" aria-label="Add or remove"><option value="add" @selected(old('direction') !== 'remove')>Add</option><option value="remove" @selected(old('direction') === 'remove')>Remove</option></select>
                        <input type="number" name="amount" min="1" max="100000" step="1" required value="{{ old('change') === 'adjust' ? old('amount') : '' }}" placeholder="Amount" aria-label="Amount" style="max-width:120px">
                        <select name="unit" aria-label="What">@foreach (\App\Lines\LineService::ADJUST_UNITS as $k => $label)<option value="{{ $k }}" @selected(old('unit') === $k)>{{ $label }}</option>@endforeach</select>
                        @if ($askCode)<input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">@endif
                        {!! $reasonField !!}
                        <button class="btn ghost" type="submit">Send</button>
                    </form>
                    <div class="block-label" style="margin:16px 0 8px">Change the plan's expiry at {{ $l->carrier->name }}</div>
                    <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Change the plan expiry of {{ $l->number() }} at {{ $l->carrier->name }}?" data-busy="Sending…" class="pf-form">@csrf
                        <input type="hidden" name="change" value="expiry">
                        <input type="date" name="expiry_date" required min="{{ now()->format('Y-m-d') }}" value="{{ old('change') === 'expiry' ? old('expiry_date') : '' }}" aria-label="New expiry date">
                        <select name="date_format" aria-label="Date format sent">@foreach (\App\Lines\LineService::EXPIRY_FORMATS as $k => $label)<option value="{{ $k }}" @selected(old('date_format') === $k)>Send as {{ $label }}</option>@endforeach</select>
                        @if ($askCode)<input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">@endif
                        {!! $reasonField !!}
                        <button class="btn ghost" type="submit">Change expiry</button>
                    </form>
                    <p class="hint" style="margin:6px 0 0">The carrier's date is read back after the change: the BSS's paid-through date follows only when it is the date asked for. Testing the format: pick a day after the 12th (e.g. the 20th), so a swapped month and day cannot look right.</p>
                    @include('staff.lines._result', ['box' => 'balance'])
                </x-section>
            @endif

            <x-section id="lc-network" title="Network" :lead="$t5Line ? 'Network reset clears where the phone is registered; the customer then restarts the phone.' : null">
                @if ($t5Line && $n && $inService)
                    <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Send a network reset for {{ $l->number() }}?" class="pf-form">@csrf
                        <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="change" value="network_reset">
                        {!! $reasonField !!}
                        <button class="btn ghost" type="submit">Network reset</button>
                    </form>
                @elseif ($bssReady)
                    @include('staff.lines._network-rows')
                @else
                    <p class="empty" style="margin:0">Only a line in service.</p>
                @endif
            </x-section>

            <x-section id="lc-voicemail" title="Voicemail" :lead="$t5Line ? 'Password reset: the customer sets a new voicemail password the next time they call voicemail.' : null">
                @if ($t5Line && $n && $inService)
                    <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Reset the voicemail password for {{ $l->number() }}?" class="pf-form">@csrf
                        <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="change" value="vm_reset">
                        {!! $reasonField !!}
                        <button class="btn ghost" type="submit">Reset voicemail password</button>
                    </form>
                @elseif ($bssReady)
                    @include('staff.lines._voicemail-rows')
                @else
                    <p class="empty" style="margin:0">Only a line in service.</p>
                @endif
            </x-section>

            <x-section id="lc-device" title="Device swap" lead="A new phone on the line; the number and SIM stay.">
                @if ($t5Line && $n && $inService)
                    <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Put the new phone on {{ $l->number() }}?" class="pf-form">@csrf
                        <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="change" value="device">
                        <input type="text" name="imei" inputmode="numeric" maxlength="16" required placeholder="New IMEI (dial *#06#)" aria-label="New IMEI">
                        <select name="device_reason" aria-label="Why">@foreach (\App\Telgoo5\Bridge::DEVICE_REASONS as $k => [$label])<option value="{{ $k }}">{{ $label }}</option>@endforeach</select>
                        {!! $reasonField !!}
                        <button class="btn ghost" type="submit">Swap device</button>
                                    </form>
                @elseif ($bssReady)
                    <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Check the new phone and put it on {{ $l->number() }}?" class="pf-form">@csrf
                        <input type="hidden" name="change" value="device">
                        <input type="text" name="imei" inputmode="numeric" maxlength="16" required value="{{ old('change') === 'device' ? old('imei') : '' }}" placeholder="New IMEI (dial *#06#)" aria-label="New IMEI">
                        {!! $reasonField !!}
                        <button class="btn ghost" type="submit">Check and swap</button>
                                    </form>
                @else
                    <p class="empty" style="margin:0">Only a line in service.</p>
                @endif
                @include('staff.lines._result', ['box' => 'device'])
            </x-section>

            @php
                $openPort = \App\Models\PortIn::where('line_id', $l->id)->whereIn('status', \App\Models\PortIn::OPEN)->latest('id')->first();
            @endphp
            @if ($t5Line)
            <x-section title="Port in a number" lead="Bring the customer's number from another carrier onto this line. The line keeps its current number until the port completes." class="full">
                @if ($openPort)
                    <p style="margin:0 0 8px"><b>Port-in of {{ preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $openPort->msisdn) }}:</b> {{ Fmt::label($openPort->status) }}
                        @if ($openPort->carrier_status)<span class="muted">· {{ $openPort->carrier_status }}</span>@endif
                        <span class="muted">· sent {{ Fmt::dateTime($openPort->created_at) }}{{ $openPort->last_checked_at ? ', checked '.Fmt::dateTime($openPort->last_checked_at) : '' }}</span></p>
                    <div class="pf-form">
                        <form method="post" action="{{ route('staff.telgoo5.port-in.check', $openPort) }}">@csrf<button class="btn sm" type="submit">Check status</button></form>
                        <form method="post" action="{{ route('staff.telgoo5.port-in.cancel', $openPort) }}" class="pf-form" data-confirm="Cancel this port-in? The number stays with the old carrier.">@csrf
                            {!! $reasonField !!}<button class="btn ghost sm" type="submit">Cancel port-in</button></form>
                    </div>
                @elseif ($t5Line && $n && $inService)
                    <form method="post" action="{{ route('staff.telgoo5.port-in') }}" autocomplete="off" data-confirm="Send this port-in to the carrier?">@csrf
                        <input type="hidden" name="line" value="{{ $l->id }}">
                        <div class="form-grid">
                            <div class="field"><label>Number to bring in</label><input type="text" name="port_number" inputmode="numeric" maxlength="14" required value="{{ old('port_number') }}"></div>
                            <div class="field"><label>Current carrier</label><input type="text" name="current_carrier" maxlength="40" required placeholder="e.g. Verizon, Cricket" value="{{ old('current_carrier') }}"></div>
                            <div class="field"><label>Account number at that carrier</label><input type="text" name="account" maxlength="40" required autocomplete="off"></div>
                            <div class="field"><label>Port-out PIN at that carrier</label><input type="password" name="pin" maxlength="20" required autocomplete="new-password"></div>
                            <div class="field"><label>First name (on that account)</label><input type="text" name="first_name" maxlength="60" required value="{{ old('first_name', $c->first_name) }}"></div>
                            <div class="field"><label>Last name</label><input type="text" name="last_name" maxlength="60" required value="{{ old('last_name', $c->last_name) }}"></div>
                            <div class="field span2"><label>Street (on that account)</label><input type="text" name="address1" maxlength="100" required value="{{ old('address1', $c->address1) }}"></div>
                            <div class="field"><label>Apt, suite</label><input type="text" name="address2" maxlength="100" value="{{ old('address2', $c->address2) }}"></div>
                            <div class="field"><label>City</label><input type="text" name="city" maxlength="60" required value="{{ old('city', $c->city) }}"></div>
                            <div class="field"><label>State</label><input type="text" name="state" maxlength="2" required value="{{ old('state', $c->state) }}"></div>
                            <div class="field"><label>ZIP</label><input type="text" name="zip" inputmode="numeric" maxlength="5" required value="{{ old('zip', $c->zip) }}"></div>
                            <div class="field wide"><label>Reason</label><input type="text" name="reason" minlength="3" maxlength="200" required placeholder="e.g. customer keeps their old number"></div>
                        </div>
                        @if ($errors->hasAny(['port_number', 'zip', 'account', 'pin', 'state']))<div class="err">{{ $errors->first() }}</div>@endif
                        <div class="form-foot"><button class="btn" type="submit">Send port-in</button></div>
                    </form>
                @else
                    <p class="empty" style="margin:0">{{ $t5Line ? 'Only a line in service.' : 'For lines the BSS runs: the number is brought in when the line is activated (Port in on the activation form).' }}</p>
                @endif
            </x-section>
            @endif

            <x-section id="lc-number" title="Number change" lead="A new phone number; the current one is lost.">
                @if ($t5Line && $n && $inService)
                    <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="Give {{ $l->number() }} a NEW phone number? The current number is lost." class="pf-form">@csrf
                        <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="change" value="number">
                        <input type="text" name="zip" inputmode="numeric" maxlength="5" placeholder="ZIP for the new number (optional)" aria-label="ZIP">
                        {!! $reasonField !!}
                        <button class="btn ghost" type="submit">Change number</button>
                    </form>
                @elseif ($bssReady)
                    <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Give {{ $l->number() }} a NEW phone number? The current number is lost." class="pf-form">@csrf
                        <input type="hidden" name="change" value="number">
                        <input type="text" name="zip" inputmode="numeric" maxlength="5" required value="{{ $l->zip }}" placeholder="ZIP for the new number" aria-label="ZIP">
                        {!! $reasonField !!}
                        <button class="btn ghost" type="submit">Change number</button>
                                    </form>
                @else
                    <p class="empty" style="margin:0">Only a line in service.</p>
                @endif
                @include('staff.lines._result', ['box' => 'number'])
            </x-section>
        @endif

        <x-section title="SIM / eSIM swap" lead="The number stays; the old SIM stops working. Needs a second person: you ask, a CSR Manager (not you) approves under Approvals.">
            @if ($pendingSwap)
                <p style="margin:0 0 8px"><b>Waiting for approval:</b> {{ \App\Models\LineRequest::KINDS[$pendingSwap->kind] }}, asked by {{ $pendingSwap->requester?->name }} {{ Fmt::dateTime($pendingSwap->created_at) }} ({{ $pendingSwap->reason }}).</p>
                @if ($pendingSwap->requested_by === auth()->id())
                    <form method="post" action="{{ route('staff.approvals.reject', $pendingSwap) }}" data-confirm="Withdraw your request?">@csrf<button class="btn ghost sm" type="submit">Withdraw</button></form>
                @elseif ($manager)
                    <a class="btn sm" href="{{ route('staff.approvals') }}">Approvals</a>
                @endif
            @elseif (($t5Line && $n && $inService) || $bssReady)
                <form method="post" action="{{ route('staff.lines.swap-request', $l) }}" class="pf-form">@csrf
                    <select name="kind" aria-label="SIM or eSIM"><option value="sim_swap">New physical SIM</option><option value="esim_swap">New eSIM</option></select>
                    <input type="text" name="new_sim" inputmode="numeric" maxlength="22" placeholder="{{ $t5Line ? 'New SIM number (physical)' : 'New SIM number (eSIM: empty takes the next free one)' }}" aria-label="New SIM number">
                    <select name="sim_reason" aria-label="Why">@foreach (\App\Telgoo5\Bridge::SIM_REASONS as $k => [$label])<option value="{{ $k }}">{{ $label }}</option>@endforeach</select>
                    {!! $reasonField !!}
                    <button class="btn ghost" type="submit">Ask for approval</button>
                    @error('new_sim')<div class="err">{{ $message }}</div>@enderror
                </form>
            @else
                <p class="empty" style="margin:0">Only a line in service.</p>
            @endif
        </x-section>

        @if ($manager)
            <x-section title="Suspend / restore" lead="Lost or stolen phone, or the customer asks: a hotline is added; the plan and renewals continue.">
                @if ($t5Line)
                    <p class="empty" style="margin:0">Telgoo5 lines: in Telgoo5's own screens for now (a restore there sets the account Active).</p>
                @elseif ($l->hotlined)
                    <form method="post" action="{{ route('staff.lines.unsuspend', $l) }}" data-confirm="Lift the suspension on {{ $l->number() }}?" class="pf-form">@csrf<button class="btn ghost" type="submit">Remove hotline</button></form>
                @elseif ($l->status === 'active')
                    <form method="post" action="{{ route('staff.lines.suspend', $l) }}" data-confirm="Suspend {{ $l->number() }}?" class="pf-form">@csrf
                        <select name="reason" aria-label="Why">@foreach (\App\Lines\LineService::HOTLINE_REASONS as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select>
                        <button class="btn ghost" type="submit">Suspend line</button>
                    </form>
                @else
                    <p class="empty" style="margin:0">Only an active line can be suspended.</p>
                @endif
            </x-section>
            @unless ($t5Line)
                @include('staff.lines._unpaid-test', ['line' => $l])
            @endunless

            <x-section id="lc-cancel" title="Cancel line" lead="Disconnects the line at the carrier. The customer loses service; the number can be reconnected within the plan's retention days. Authenticator code needed.">
                @if ($t5Line && $n && $inService)
                    <form method="post" action="{{ route('staff.telgoo5.line-change') }}" data-confirm="CANCEL {{ $l->number() }} at the carrier? The customer loses service." class="pf-form">@csrf
                        <input type="hidden" name="number" value="{{ $n }}"><input type="hidden" name="change" value="cancel">
                        @if ($askCode)<input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">@endif
                        {!! $reasonField !!}
                        <button class="btn danger" type="submit">Cancel line</button>
                    </form>
                @elseif ($bssReady)
                    <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="CANCEL {{ $l->number() }} at the carrier? The customer loses service." class="pf-form">@csrf
                        <input type="hidden" name="change" value="cancel">
                        @if ($askCode)<input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">@endif
                        {!! $reasonField !!}
                        <button class="btn danger" type="submit">Cancel line</button>
                                    </form>
                @elseif ($reconnectUntil && $reconnectUntil->isFuture())
                    @php
                        $reFee = (int) ($l->plan?->lifecycle()['reactivation_fee_cents']['value'] ?? 0);
                    @endphp
                    <p style="margin:0 0 8px">Cancelled. The number can be reconnected until <b>{{ $reconnectUntil->format('M j, Y') }}</b>: the plan price{{ $reFee ? ' and the reactivation fee ('.Fmt::money($reFee).')' : '' }} come from the account wallet.</p>
                    <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Reconnect {{ $l->number() }}? The wallet is charged." class="pf-form">@csrf
                        <input type="hidden" name="change" value="reconnect">
                        <select name="plan" aria-label="Plan">@foreach ($plans as $p)<option value="{{ $p->id }}" @selected($p->id === $l->plan_id)>{{ $p->name }}</option>@endforeach</select>
                        {!! $reasonField !!}
                        <button class="btn" type="submit">Reconnect</button>
                    </form>
                @elseif (! $t5Line && $l->status === 'deactivated')
                    <p class="empty" style="margin:0">Cancelled; past the number's retention window, so it cannot be reconnected.</p>
                @else
                    <p class="empty" style="margin:0">Only a line in service.</p>
                @endif
                @include('staff.lines._result', ['box' => 'cancel'])
            </x-section>
        @endif
    </div>
</div>
