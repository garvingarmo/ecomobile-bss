{{-- One line of an activation order. $i: index (or __I__ in the template); $l: old values. --}}
@php
    $l = $l ?? [];
    $p = (array) ($l['port'] ?? []);
    $e = fn ($f) => $errors->first("lines.{$i}.{$f}");
    $type = ($l['type'] ?? 'new') === 'port' ? 'port' : 'new';
    $esim = ($l['esim'] ?? '0') === '1';
    $same = ($p['same'] ?? '1') === '1';
@endphp
<fieldset class="order-line" data-line>
    <legend><span data-line-title>Line {{ is_int($i) ? $i + 1 : '' }}</span> <button type="button" class="btn ghost sm" data-remove-line>Remove</button></legend>
    <div class="form-grid">
        <div class="field"><label>Network</label><select name="lines[{{ $i }}][carrier]" data-carrier required>@foreach ($carriers as $c)<option value="{{ $c->code }}" @selected(($l['carrier'] ?? '') === $c->code)>{{ $c->name }}</option>@endforeach</select>@if ($e('carrier'))<div class="err">{{ $e('carrier') }}</div>@endif</div>
        <div class="field span2"><label>Plan</label><select name="lines[{{ $i }}][plan]" data-plan required><option value="">Choose a plan</option>@foreach ($plans as $pl)<option value="{{ $pl->id }}" data-price="{{ $prices[$pl->id] ?? 0 }}" @selected((int) ($l['plan'] ?? 0) === $pl->id)>{{ $pl->name }} · {{ Fmt::money($prices[$pl->id] ?? 0) }}</option>@endforeach</select>@if ($e('plan'))<div class="err">{{ $e('plan') }}</div>@endif</div>
        <div class="field"><label>SIM</label><select name="lines[{{ $i }}][esim]" data-esim><option value="0" @selected(! $esim)>Physical SIM</option><option value="1" @selected($esim)>eSIM</option></select>@if ($e('esim'))<div class="err">{{ $e('esim') }}</div>@endif</div>
        <div class="field" data-sim-field @if ($esim) hidden @endif><label>SIM number (ICCID)</label><div class="input-row"><input type="text" inputmode="numeric" name="lines[{{ $i }}][iccid]" value="{{ $l['iccid'] ?? '' }}" maxlength="30" autocomplete="off" data-iccid><button type="button" class="btn ghost sm" data-check="sim">Check</button></div><div class="hint" data-check-result="sim"></div>@if ($e('iccid'))<div class="err">{{ $e('iccid') }}</div>@endif</div>
        <div class="field"><label>Phone IMEI <span data-imei-optional>{{ $esim ? '' : '(optional)' }}</span></label><input type="text" inputmode="numeric" name="lines[{{ $i }}][imei]" value="{{ $l['imei'] ?? '' }}" maxlength="20" placeholder="15 digits (dial *#06#)" autocomplete="off">@if ($e('imei'))<div class="err">{{ $e('imei') }}</div>@endif</div>
        <div class="field"><label>Number</label><select name="lines[{{ $i }}][type]" data-type><option value="new" @selected($type === 'new')>New number</option><option value="port" @selected($type === 'port')>Port a number</option></select></div>
        <div class="field"><label>Turn on Wi-Fi Calling</label><select name="lines[{{ $i }}][wifi_calling]"><option value="1" @selected(($l['wifi_calling'] ?? '1') !== '0')>On</option><option value="0" @selected(($l['wifi_calling'] ?? '1') === '0')>Off</option></select></div>
    </div>
    <div class="port-block" data-port @if ($type !== 'port') hidden @endif>
        <div class="form-grid">
            <div class="field"><label>Number to port</label><div class="input-row"><input type="text" inputmode="numeric" name="lines[{{ $i }}][port][number]" value="{{ $p['number'] ?? '' }}" maxlength="14" autocomplete="off" data-port-number><button type="button" class="btn ghost sm" data-check="port">Validate</button></div><div class="hint" data-check-result="port"></div>@if ($e('port.number') ?: $e('port.msisdn'))<div class="err">{{ $e('port.number') ?: $e('port.msisdn') }}</div>@endif</div>
            <div class="field"><label>Account number at the old carrier</label><input type="text" name="lines[{{ $i }}][port][account]" value="{{ $p['account'] ?? '' }}" maxlength="30" autocomplete="off">@if ($e('port.account'))<div class="err">{{ $e('port.account') }}</div>@endif</div>
            <div class="field"><label>Port PIN / password</label><input type="password" name="lines[{{ $i }}][port][pin]" maxlength="20" autocomplete="new-password">@if ($e('port.pin'))<div class="err">{{ $e('port.pin') }}</div>@endif<div class="hint">Never saved; erased when the port is done.</div></div>
            <div class="field wide checks"><label><input type="hidden" name="lines[{{ $i }}][port][same]" value="0"><input type="checkbox" name="lines[{{ $i }}][port][same]" value="1" data-same @checked($same)> Name and address on the old account are the same as the customer's</label></div>
        </div>
        <div class="form-grid" data-port-owner @if ($same) hidden @endif>
            <div class="field"><label>First name</label><input type="text" name="lines[{{ $i }}][port][first_name]" value="{{ $p['first_name'] ?? '' }}" maxlength="60">@if ($e('port.first_name'))<div class="err">{{ $e('port.first_name') }}</div>@endif</div>
            <div class="field"><label>Last name</label><input type="text" name="lines[{{ $i }}][port][last_name]" value="{{ $p['last_name'] ?? '' }}" maxlength="60">@if ($e('port.last_name'))<div class="err">{{ $e('port.last_name') }}</div>@endif</div>
            <div class="field span2"><label>Address</label><input type="text" name="lines[{{ $i }}][port][street1]" value="{{ $p['street1'] ?? '' }}" maxlength="100"></div>
            <div class="field"><label>Apt / unit</label><input type="text" name="lines[{{ $i }}][port][street2]" value="{{ $p['street2'] ?? '' }}" maxlength="100"></div>
            <div class="field"><label>City</label><input type="text" name="lines[{{ $i }}][port][city]" value="{{ $p['city'] ?? '' }}" maxlength="60"></div>
            <div class="field"><label>State</label><select name="lines[{{ $i }}][port][state]"><option value=""></option>@foreach (\App\Customers\CustomerForm::STATES as $st)<option value="{{ $st }}" @selected(($p['state'] ?? '') === $st)>{{ $st }}</option>@endforeach</select></div>
            <div class="field"><label>ZIP</label><input type="text" inputmode="numeric" name="lines[{{ $i }}][port][zip]" value="{{ $p['zip'] ?? '' }}" maxlength="5">@if ($e('port.zip'))<div class="err">{{ $e('port.zip') }}</div>@endif</div>
        </div>
    </div>
</fieldset>
