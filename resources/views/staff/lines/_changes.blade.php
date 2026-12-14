{{--
    Line changes for a line the BSS runs, on the line's own page (owner, Dec 14 2026: the same forms as the profile's
    Line actions). Posts to staff.lines.change. SIM / eSIM swaps need the caller verified, so they stay on the profile.
    Expects $l (the line). CSR Manager and admin.
--}}
@php
    $ready = $l->msisdn && in_array($l->status, ['pending_payment', 'active', 'hotlined', 'suspended'], true);
    $until = $l->status === 'deactivated' ? app(\App\Lines\LineService::class)->reconnectUntil($l) : null;
    $why = '<input type="text" name="reason" minlength="3" maxlength="200" required placeholder="Reason" aria-label="Reason">';
@endphp
@if ($ready)
    <x-section title="Voicemail and network" lead="Voicemail reset: the customer sets a new voicemail password. Network reset: the customer then restarts the phone. Network lookup only reads what the network holds for the line.">
        <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Send this to the carrier for {{ $l->number() }}?" class="inline-form">@csrf
            <select name="change" aria-label="What">
                <option value="hlr">Network lookup (read only)</option>
                <option value="vm_reset">Voicemail password reset</option>
                <option value="vm_language">Voicemail language</option>
                <option value="network_reset">Network reset</option>
            </select>
            <select name="language" aria-label="Voicemail language"><option value="en">English</option><option value="es">Spanish</option></select>
            <button class="btn ghost" type="submit">Send</button>
        </form>
        <p class="hint" style="margin-top:8px">The language is used only for "Voicemail language".</p>
    </x-section>

    <x-section title="Device swap" lead="A new phone on the line; the number and SIM stay. The carrier checks the phone first.">
        <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Check the new phone and put it on {{ $l->number() }}?" class="inline-form">@csrf
            <input type="hidden" name="change" value="device">
            <input type="text" name="imei" inputmode="numeric" maxlength="16" required placeholder="New IMEI (dial *#06#)" aria-label="New IMEI">
            {!! $why !!}
            <button class="btn ghost" type="submit">Check and swap</button>
        </form>
        @error('imei')<div class="err">{{ $message }}</div>@enderror
    </x-section>

    <x-section title="Number change" lead="A new phone number in the ZIP's area; the current number is lost.">
        <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Give {{ $l->number() }} a NEW phone number? The current number is lost." class="inline-form">@csrf
            <input type="hidden" name="change" value="number">
            <input type="text" name="zip" inputmode="numeric" maxlength="5" required value="{{ $l->zip }}" placeholder="ZIP for the new number" aria-label="ZIP">
            {!! $why !!}
            <button class="btn ghost" type="submit">Change number</button>
        </form>
        @error('zip')<div class="err">{{ $message }}</div>@enderror
    </x-section>

    <x-section title="SIM / eSIM swap" lead="Needs the caller verified and a second person to approve.">
        <a class="btn ghost" href="{{ route('staff.customers.show', ['customer' => $l->customer_id, 'tab' => 'lines', 'line' => $l->id]) }}">Ask on the customer's page</a>
    </x-section>

    <x-section title="Cancel line" lead="Disconnects the line at the carrier. The customer loses service; the number can be reconnected within the plan's retention days. Authenticator code needed.">
        <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="CANCEL {{ $l->number() }} at the carrier? The customer loses service." class="inline-form">@csrf
            <input type="hidden" name="change" value="cancel">
            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required placeholder="Authenticator code" aria-label="Authenticator code">
            {!! $why !!}
            <button class="btn danger" type="submit">Cancel line</button>
        </form>
        @error('code')<div class="err">{{ $message }}</div>@enderror
    </x-section>
@elseif ($until && $until->isFuture())
    @php
        $fee = (int) ($l->plan?->lifecycle()['reactivation_fee_cents']['value'] ?? 0);
    @endphp
    <x-section title="Reconnect" lead="Cancelled. The number can be reconnected until {{ $until->format('M j, Y') }}: the plan price{{ $fee ? ' and the reactivation fee ('.Fmt::money($fee).')' : '' }} come from the account wallet.">
        <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Reconnect {{ $l->number() }}? The wallet is charged." class="inline-form">@csrf
            <input type="hidden" name="change" value="reconnect">
            <select name="plan" aria-label="Plan">@foreach (\App\Http\Controllers\Staff\LineController::plans($l->carrier_id) as $p)<option value="{{ $p->id }}" @selected($p->id === $l->plan_id)>{{ $p->name }}</option>@endforeach</select>
            {!! $why !!}
            <button class="btn" type="submit">Reconnect</button>
        </form>
    </x-section>
@endif
