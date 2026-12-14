{{-- Port-in of a line the BSS runs: status, check, cancel and fix (line page and profile). Expects $line. --}}
@php
    $admin = auth()->user()->hasRole('admin');
    $manager = auth()->user()->hasRole('csr_manager');
@endphp
@if ($line->portIn)
    @php
        $port = $line->portIn;
        $pb = (array) $port->billing;
    @endphp
    <x-section class="full" title="Port-in" :lead="$port->open() ? 'The number is moving from the old carrier. Checked every 15 minutes; the line activates when the port completes. Cancelled automatically after 30 days.' : null">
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
