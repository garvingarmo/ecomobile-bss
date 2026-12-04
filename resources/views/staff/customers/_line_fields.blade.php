{{-- The line part of an activation. $newAccount: the service ZIP defaults to the address ZIP (field line_zip). --}}
@php
    $imeiAsk = \App\Support\Settings::get('activation.imei');
    $newAccount = $newAccount ?? false;
@endphp
<div class="form-grid">
    <div class="field"><label for="carrier">Carrier</label><select id="carrier" name="carrier" required>@foreach ($carriers as $c)<option value="{{ $c->code }}" @selected(old('carrier') === $c->code)>{{ $c->name }}</option>@endforeach</select></div>
    <div class="field"><label for="plan">Plan</label><select id="plan" name="plan" required>@foreach ($plans as $p)<option value="{{ $p->id }}" @selected((int) old('plan') === $p->id)>{{ $p->name }} ({{ $p->code }})</option>@endforeach</select></div>
    <div class="field"><label for="iccid">SIM number (ICCID)</label><input id="iccid" type="text" inputmode="numeric" name="iccid" value="{{ old('iccid') }}" maxlength="30" required autocomplete="off">@error('iccid')<div class="err">{{ $message }}</div>@enderror</div>
    @if ($imeiAsk !== 'off')
        <div class="field"><label for="imei">Phone IMEI{{ $imeiAsk === 'required' ? '' : ' (optional)' }}</label><input id="imei" type="text" inputmode="numeric" name="imei" value="{{ old('imei') }}" maxlength="20" @required($imeiAsk === 'required') autocomplete="off"><div class="hint">Dial *#06# on the phone.</div>@error('imei')<div class="err">{{ $message }}</div>@enderror</div>
    @endif
    @if ($newAccount)
        <div class="field"><label for="line_zip">Service ZIP code (optional)</label><input id="line_zip" type="text" inputmode="numeric" name="line_zip" value="{{ old('line_zip') }}" maxlength="5"><div class="hint">Empty: the address ZIP.</div></div>
    @else
        <div class="field"><label for="zip">Service ZIP code</label><input id="zip" type="text" inputmode="numeric" name="zip" value="{{ old('zip', $customer->zip) }}" maxlength="5" required>@error('zip')<div class="err">{{ $message }}</div>@enderror</div>
    @endif
    <div class="field wide checks"><label><input type="checkbox" name="paid" value="1" @checked(old('paid', '1') === '1')> Top-up paid: start the plan right after activation</label><div class="hint">Off: the line waits on the carrier's activation plan (hotlined) until Top up is pressed on its page.</div></div>
    <div class="field wide"><label for="label">Label (optional)</label><input id="label" type="text" name="label" value="{{ old('label') }}" maxlength="100" placeholder="e.g. Test line"><div class="hint">For staff only.</div></div>
</div>
