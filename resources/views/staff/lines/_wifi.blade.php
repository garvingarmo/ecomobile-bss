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
        <div class="inline-form" style="margin-top:14px;flex-wrap:wrap;gap:8px">
            @foreach (['add' => 'Add Wi-Fi Calling', 'remove' => 'Remove Wi-Fi Calling', 'check' => 'Check at '.$line->carrier->name] as $act => $label)
                <form method="post" action="{{ route('staff.lines.wifi-calling', $line) }}" @if ($act === 'remove') data-confirm="Remove Wi-Fi Calling from this line?" @endif>
                    @csrf<input type="hidden" name="action" value="{{ $act }}">
                    <button class="btn {{ $act === 'add' ? '' : 'ghost' }} sm" type="submit" @disabled($act === 'add' && ! $e911)>{{ $label }}</button>
                </form>
            @endforeach
        </div>
        <details class="edit-block" style="margin-top:14px">
            <summary class="edit-summary">Update the E911 address</summary>
            <form method="post" action="{{ route('staff.lines.wifi-calling', $line) }}">
                @csrf<input type="hidden" name="action" value="update">
                <div class="form-grid">
                    <div class="field span2"><label for="e-street1">Street</label><input id="e-street1" type="text" name="street1" value="{{ old('street1', $e911?->street1) }}" maxlength="100" required>@error('street1')<div class="err">{{ $message }}</div>@enderror</div>
                    <div class="field"><label for="e-street2">Apt, suite (optional)</label><input id="e-street2" type="text" name="street2" value="{{ old('street2', $e911?->street2) }}" maxlength="100"></div>
                    <div class="field"><label for="e-city">City</label><input id="e-city" type="text" name="city" value="{{ old('city', $e911?->city) }}" maxlength="60" required></div>
                    <div class="field"><label for="e-state">State</label><select id="e-state" name="state" required><option value=""></option>@foreach (\App\Customers\CustomerForm::STATES as $st)<option value="{{ $st }}" @selected(old('state', $e911?->state) === $st)>{{ $st }}</option>@endforeach</select></div>
                    <div class="field"><label for="e-zip">ZIP code</label><input id="e-zip" type="text" inputmode="numeric" name="zip" value="{{ old('zip', $e911?->zip) }}" maxlength="5" required>@error('zip')<div class="err">{{ $message }}</div>@enderror</div>
                    @if ($errors->has('street1') || old('address_as_entered'))<div class="field span2"><label class="check"><input type="checkbox" name="address_as_entered" value="1" @checked(old('address_as_entered'))> Use the address as entered (USPS does not know it; the carrier may refuse it)</label></div>@endif
                </div>
                <div class="form-foot"><button class="btn" type="submit">Update E911 address</button></div>
            </form>
        </details>
    </x-section>
@endif
