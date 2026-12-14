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
    <x-section title="Network" lead="Network lookup reads what the network holds for the line (changes nothing). Network reset clears where the phone is registered; the customer then restarts the phone.">
        <div class="inline-form">
            <form method="post" action="{{ route('staff.lines.change', $l) }}">@csrf<input type="hidden" name="change" value="hlr"><button class="btn ghost" type="submit">Network lookup</button></form>
            <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Send a network reset for {{ $l->number() }}? The customer then restarts the phone.">@csrf<input type="hidden" name="change" value="network_reset"><button class="btn ghost" type="submit">Network reset</button></form>
        </div>
    </x-section>

    <x-section title="Voicemail" lead="Password reset: the customer sets a new voicemail password the next time they call voicemail.">
        <div class="inline-form">
            <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Reset the voicemail password for {{ $l->number() }}?">@csrf<input type="hidden" name="change" value="vm_reset"><button class="btn ghost" type="submit">Reset voicemail password</button></form>
            <form method="post" action="{{ route('staff.lines.change', $l) }}" class="inline-form" data-confirm="Change the voicemail language for {{ $l->number() }}?">@csrf<input type="hidden" name="change" value="vm_language">
                <select name="language" aria-label="Voicemail language"><option value="en">English</option><option value="es">Spanish</option></select>
                <button class="btn ghost" type="submit">Set language</button></form>
        </div>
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
