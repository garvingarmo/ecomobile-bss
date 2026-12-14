{{-- Wi-Fi Calling and the E911 address of a line the BSS runs (line page and profile). CSR Manager. Expects $line. --}}
@php
    $admin = auth()->user()->hasRole('admin');
    $manager = auth()->user()->hasRole('csr_manager');
@endphp
@if (in_array($line->status, ['active', 'hotlined'], true))
    @php
        $e911 = app(\App\Lines\LineService::class)->lineE911($line);
    @endphp
    <x-section class="full" title="Wi-Fi Calling" :lead="'Needs an E911 address: where the customer is when calling 911 over Wi-Fi. It is added with each plan when the plan has it.'">
        <x-facts cols="2" :items="[
            'Wi-Fi Calling' => $line->wifi_calling ? Fmt::badge($line->wifi_calling === 'on' ? 'ok' : 'neutral', $line->wifi_calling === 'on' ? 'On' : 'Off') : 'Not known (Check at the carrier)',
            'E911 address' => $line->e911Text() ?? (($e911 ? $line->customer->address().' (service address)' : 'none')),
        ]" />
        @php
            // the address shown in the form: the line's E911 address, else the customer's service address (owner, Dec 14
            // 2026: always asked when adding, pre-filled, can be changed)
            $c = $line->customer;
            $a = [
                'street1' => old('street1', $e911?->street1 ?? $c?->address1),
                'street2' => old('street2', $e911?->street2 ?? $c?->address2),
                'city' => old('city', $e911?->city ?? $c?->city),
                'state' => old('state', $e911?->state ?? $c?->state),
                'zip' => old('zip', $e911?->zip ?? $c?->zip),
            ];
            $on = $line->wifi_calling === 'on';
        @endphp
        @foreach ($on ? ['update'] : ['add'] as $act)
            @if ($act === 'update')
                <details class="edit-block" style="margin-top:14px" @if ($errors->hasAny(['street1', 'zip'])) open @endif>
                <summary class="edit-summary">Update the E911 address</summary>
            @else
                <div class="block-label" style="margin:16px 0 8px">Add Wi-Fi Calling: the E911 address</div>
                <p class="hint" style="margin:0 0 10px">Where the customer is when calling 911 over Wi-Fi. Filled in from {{ $e911 && $line->e911Text() ? 'the line\'s E911 address' : 'the customer\'s service address' }}; change it if the customer will be elsewhere.</p>
            @endif
            <form method="post" action="{{ route('staff.lines.wifi-calling', $line) }}" @if ($act === 'add') data-confirm="Add Wi-Fi Calling to {{ $line->number() }} with this E911 address?" data-busy="Adding…" @else data-busy="Updating…" @endif>
                @csrf<input type="hidden" name="action" value="{{ $act }}">
                <div class="form-grid">
                    <div class="field span2"><label for="e-street1-{{ $act }}">Street</label><input id="e-street1-{{ $act }}" type="text" name="street1" value="{{ $a['street1'] }}" maxlength="100" required placeholder="Start typing the address">@error('street1')<div class="err">{{ $message }}</div>@enderror</div>
                    <div class="field"><label for="e-street2-{{ $act }}">Apt, suite (optional)</label><input id="e-street2-{{ $act }}" type="text" name="street2" value="{{ $a['street2'] }}" maxlength="100"></div>
                    <div class="field"><label for="e-city-{{ $act }}">City</label><input id="e-city-{{ $act }}" type="text" name="city" value="{{ $a['city'] }}" maxlength="60" required></div>
                    <div class="field"><label for="e-state-{{ $act }}">State</label><select id="e-state-{{ $act }}" name="state" required><option value=""></option>@foreach (\App\Customers\CustomerForm::STATES as $st)<option value="{{ $st }}" @selected($a['state'] === $st)>{{ $st }}</option>@endforeach</select></div>
                    <div class="field"><label for="e-zip-{{ $act }}">ZIP code</label><input id="e-zip-{{ $act }}" type="text" inputmode="numeric" name="zip" value="{{ $a['zip'] }}" maxlength="5" required>@error('zip')<div class="err">{{ $message }}</div>@enderror</div>
                    @if ($errors->has('street1') || old('address_as_entered'))<div class="field span2"><label class="check"><input type="checkbox" name="address_as_entered" value="1" @checked(old('address_as_entered'))> Use the address as entered (USPS does not know it; the carrier may refuse it)</label></div>@endif
                </div>
                <div class="form-foot"><button class="btn" type="submit">{{ $act === 'add' ? 'Add Wi-Fi Calling' : 'Update E911 address' }}</button></div>
            </form>
            @if ($act === 'update')</details>@endif
        @endforeach
        <div class="inline-form" style="margin-top:14px;flex-wrap:wrap;gap:8px">
            @if ($on)
                <form method="post" action="{{ route('staff.lines.wifi-calling', $line) }}" data-confirm="Remove Wi-Fi Calling from this line?">@csrf<input type="hidden" name="action" value="remove"><button class="btn ghost sm" type="submit">Remove Wi-Fi Calling</button></form>
            @endif
            <form method="post" action="{{ route('staff.lines.wifi-calling', $line) }}" data-busy="Checking…">@csrf<input type="hidden" name="action" value="check"><button class="btn ghost sm" type="submit">Check at {{ $line->carrier->name }}</button></form>
        </div>
    </x-section>
@endif
