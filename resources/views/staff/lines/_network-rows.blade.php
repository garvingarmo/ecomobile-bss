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
    <div class="lc-row">
        <div class="lc-row-label"><b>Phone check</b><span>What the network knows about a phone by its IMEI: compatibility, VoLTE and 911, Wi-Fi Calling, eSIM, 5G, bands. Changes nothing.</span></div>
        <form method="post" action="{{ route('staff.lines.change', $l) }}" class="lc-choice" data-busy="Checking…">@csrf<input type="hidden" name="change" value="device_check">
            <input type="text" name="imei" inputmode="numeric" maxlength="16" required value="{{ old('change') === 'device_check' ? old('imei') : $l->imei }}" placeholder="IMEI (dial *#06#)" aria-label="IMEI" style="max-width:190px">
            <button class="btn ghost" type="submit">Check phone</button>
        </form>
    </div>
    @include('staff.lines._result', ['box' => 'network', 'only' => ['device_check']])
</div>
