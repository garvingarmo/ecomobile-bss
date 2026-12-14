{{-- Network box rows for a line the BSS runs (line page and profile). Expects $l. --}}
<div class="lc-rows">
    <div class="lc-row">
        <div class="lc-row-label"><b>Network lookup</b><span>What the network holds for the line: SIM status, phone, features. Changes nothing.</span></div>
        <form method="post" action="{{ route('staff.lines.change', $l) }}" data-busy="Looking up…">@csrf<input type="hidden" name="change" value="hlr"><button class="btn ghost" type="submit">Look up</button></form>
    </div>
    @include('staff.lines._result', ['box' => 'network', 'only' => ['hlr']])
    <div class="lc-row">
        <div class="lc-row-label"><b>Network reset</b><span>Clears where the phone is registered. Ask the customer to turn the phone off and on afterwards.</span></div>
        <form method="post" action="{{ route('staff.lines.change', $l) }}" data-confirm="Send a network reset for {{ $l->number() }}? The customer then restarts the phone." data-busy="Resetting…">@csrf<input type="hidden" name="change" value="network_reset"><button class="btn ghost" type="submit">Reset network</button></form>
    </div>
    @include('staff.lines._result', ['box' => 'network', 'only' => ['network_reset']])
    @php
        $netImei = \App\Lines\LiveStatus::networkImei($l);
        $checkImei = old('change') === 'device_check' ? old('imei') : ($netImei['imei'] ?? $l->imei);
    @endphp
    <div class="lc-row">
        <div class="lc-row-label"><b>Phone check</b><span>What the network knows about a phone by its IMEI: compatibility, VoLTE and 911, Wi-Fi Calling, eSIM, 5G, bands. Changes nothing.
            @if ($netImei) The IMEI is the one the network saw {{ \Illuminate\Support\Carbon::parse($netImei['at'])->diffForHumans() }} (Live status / Network lookup).@elseif ($l->imei) The IMEI is the line's own; press Live status for the one the network sees.@else Press Live status to fill in the IMEI the network sees.@endif</span></div>
        <form method="post" action="{{ route('staff.lines.change', $l) }}" class="lc-choice" data-busy="Checking…">@csrf<input type="hidden" name="change" value="device_check">
            <input type="text" name="imei" inputmode="numeric" maxlength="16" required value="{{ $checkImei }}" placeholder="IMEI (dial *#06#)" aria-label="IMEI" style="max-width:190px">
            <button class="btn ghost" type="submit">Check phone</button>
        </form>
    </div>
    @include('staff.lines._result', ['box' => 'network', 'only' => ['device_check']])
</div>
