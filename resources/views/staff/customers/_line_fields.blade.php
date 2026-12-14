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
    <details class="field wide edit-block" @if (old('port_msisdn')) open @endif>
        <summary class="edit-summary">Bring the customer's number (port-in)</summary>
        <p class="hint">Leave closed for a new number. The name and address must be exactly as on the old carrier's account; empty = the customer's own.</p>
        <div class="form-grid">
            <div class="field"><label for="port_msisdn">Number to bring</label><input id="port_msisdn" type="text" inputmode="numeric" name="port_msisdn" value="{{ old('port_msisdn') }}" maxlength="14" autocomplete="off">@error('port_msisdn')<div class="err">{{ $message }}</div>@enderror</div>
            <div class="field"><label for="port_account">Account number at the old carrier</label><input id="port_account" type="text" name="port_account" value="{{ old('port_account') }}" maxlength="30" autocomplete="off">@error('port_account')<div class="err">{{ $message }}</div>@enderror</div>
            <div class="field"><label for="port_pin">Port-out PIN / passcode</label><input id="port_pin" type="password" name="port_pin" maxlength="20" autocomplete="new-password">@error('port_pin')<div class="err">{{ $message }}</div>@enderror<div class="hint">Kept encrypted and erased when the port is done.</div></div>
            <div class="field"><label for="port_first_name">Account holder first name</label><input id="port_first_name" type="text" name="port_first_name" value="{{ old('port_first_name') }}" maxlength="60">@error('port_first_name')<div class="err">{{ $message }}</div>@enderror</div>
            <div class="field"><label for="port_last_name">Last name</label><input id="port_last_name" type="text" name="port_last_name" value="{{ old('port_last_name') }}" maxlength="60">@error('port_last_name')<div class="err">{{ $message }}</div>@enderror</div>
            <div class="field span2"><label for="port_street1">Billing street on the old account</label><input id="port_street1" type="text" name="port_street1" value="{{ old('port_street1') }}" maxlength="100"></div>
            <div class="field"><label for="port_street2">Apt, suite</label><input id="port_street2" type="text" name="port_street2" value="{{ old('port_street2') }}" maxlength="100"></div>
            <div class="field"><label for="port_city">City</label><input id="port_city" type="text" name="port_city" value="{{ old('port_city') }}" maxlength="60"></div>
            <div class="field"><label for="port_state">State</label><select id="port_state" name="port_state"><option value=""></option>@foreach (\App\Customers\CustomerForm::STATES as $st)<option value="{{ $st }}" @selected(old('port_state') === $st)>{{ $st }}</option>@endforeach</select>@error('port_state')<div class="err">{{ $message }}</div>@enderror</div>
            <div class="field"><label for="port_zip">ZIP code</label><input id="port_zip" type="text" inputmode="numeric" name="port_zip" value="{{ old('port_zip') }}" maxlength="5">@error('port_zip')<div class="err">{{ $message }}</div>@enderror</div>
            <div class="field"><label for="port_authorized_by">Authorized by (optional)</label><input id="port_authorized_by" type="text" name="port_authorized_by" value="{{ old('port_authorized_by') }}" maxlength="120"><div class="hint">Empty: the account holder.</div></div>
        </div>
    </details>
    <div class="field wide"><label for="paid">Payment</label>
        <select id="paid" name="paid">
            <option value="0" @selected(old('paid') === '0')>Not paid yet: the line waits, held at the carrier</option>
            <option value="cash" @selected(old('paid') === 'cash')>Paid in cash: start the plan right away</option>
            <option value="card" @selected(old('paid') === 'card')>Paid by card at the store: start the plan right away</option>
            <option value="other" @selected(old('paid') === 'other')>Paid another way: start the plan right away</option>
        </select>
        <div class="hint">Every new line is activated held at the carrier (on its activation plan, e.g. PWG 999). The payment starts it: the plan, then the hotline comes off, and the plan period runs from then.</div></div>
    <div class="field wide"><label for="label">Label (optional)</label><input id="label" type="text" name="label" value="{{ old('label') }}" maxlength="100" placeholder="e.g. Test line"><div class="hint">For staff only.</div></div>
</div>
