@php
    $F = \App\Customers\CustomerForm::class;
    $mark = fn ($setting) => $F::ask($setting) === 'required' ? '' : ' (optional)';
@endphp
<div class="form-grid">
    <div class="field"><label for="first_name">First name</label><input id="first_name" type="text" name="first_name" value="{{ old('first_name', $customer->first_name) }}" maxlength="60" required autocomplete="off">@error('first_name')<div class="err">{{ $message }}</div>@enderror</div>
    <div class="field"><label for="last_name">Last name</label><input id="last_name" type="text" name="last_name" value="{{ old('last_name', $customer->last_name) }}" maxlength="60" required autocomplete="off">@error('last_name')<div class="err">{{ $message }}</div>@enderror</div>
    @if ($F::ask('phone') !== 'off')
        <div class="field"><label for="phone">Contact phone{{ $mark('phone') }}</label><input id="phone" type="text" inputmode="tel" name="phone" value="{{ old('phone', $customer->phone) }}" maxlength="14" @required($F::ask('phone') === 'required')>@error('phone')<div class="err">{{ $message }}</div>@enderror</div>
    @endif
    @if ($F::ask('email') !== 'off')
        <div class="field"><label for="email">Email{{ $mark('email') }}</label><input id="email" type="email" name="email" value="{{ old('email', $customer->email) }}" maxlength="150" @required($F::ask('email') === 'required')>@error('email')<div class="err">{{ $message }}</div>@enderror</div>
    @endif
</div>
@if ($F::ask('address') !== 'off')
    <div class="block-label" style="margin-top:16px">Service address{{ $mark('address') }}</div>
    <div class="form-grid">
        <div class="field span2"><label for="address1">Street</label><input id="address1" type="text" name="address1" placeholder="Start typing the address" autocomplete="off" value="{{ old('address1', $customer->address1) }}" maxlength="100" @required($F::ask('address') === 'required')>@error('address1')<div class="err">{{ $message }}</div>@enderror</div>
        <div class="field"><label for="address2">Apt, suite (optional)</label><input id="address2" type="text" name="address2" value="{{ old('address2', $customer->address2) }}" maxlength="100"></div>
        <div class="field"><label for="city">City</label><input id="city" type="text" name="city" value="{{ old('city', $customer->city) }}" maxlength="60" @required($F::ask('address') === 'required')>@error('city')<div class="err">{{ $message }}</div>@enderror</div>
        <div class="field"><label for="state">State</label><select id="state" name="state" @required($F::ask('address') === 'required')><option value=""></option>@foreach ($F::STATES as $st)<option value="{{ $st }}" @selected(old('state', $customer->state) === $st)>{{ $st }}</option>@endforeach</select>@error('state')<div class="err">{{ $message }}</div>@enderror</div>
        <div class="field"><label for="zip">ZIP code</label><input id="zip" type="text" inputmode="numeric" name="zip" value="{{ old('zip', $customer->zip) }}" maxlength="5" @required($F::ask('address') === 'required')>@error('zip')<div class="err">{{ $message }}</div>@enderror</div>
    </div>
@endif
@if (! $customer->exists && $F::customerChoosesPin())
    <div class="form-grid" style="margin-top:16px">
        <div class="field"><label for="pin">Account PIN ({{ (int) \App\Support\Settings::get('activation.pin_length') }} digits)</label><input id="pin" type="password" inputmode="numeric" name="pin" maxlength="8" required autocomplete="new-password"><div class="hint">Protects port-outs and support calls. Not one digit repeated or a run like 1234.</div>@error('pin')<div class="err">{{ $message }}</div>@enderror</div>
    </div>
@endif
@if ($F::ask('address') !== 'off' && config('services.google_maps.key'))
    @push('scripts')
    <script>
    // Address search (Google Places, as in the dealer portal): picking a suggestion fills street, city, state and ZIP.
    window.bssPlaces = function () {
        if (!window.google || !google.maps || !google.maps.places) { return; }
        var input = document.getElementById('address1');
        if (!input) { return; }
        var ac = new google.maps.places.Autocomplete(input, {types: ['address'], componentRestrictions: {country: ['us', 'pr']}});
        // Chrome ignores autocomplete="off" on addresses: an unknown value keeps its own fill away from this field.
        var noFill = function () { if (input.getAttribute('autocomplete') !== 'bss-nofill') { input.setAttribute('autocomplete', 'bss-nofill'); } };
        noFill();
        if (window.MutationObserver) { new MutationObserver(noFill).observe(input, {attributes: true, attributeFilter: ['autocomplete']}); }
        var el = function (id) { return document.getElementById(id); };
        ac.addListener('place_changed', function () {
            var part = {}, place = ac.getPlace() || {};
            (place.address_components || []).forEach(function (c) { c.types.forEach(function (t) { part[t] = c; }); });
            var g = function (t, short) { return part[t] ? (short ? part[t].short_name : part[t].long_name) : ''; };
            input.value = [g('street_number'), g('route')].filter(Boolean).join(' ') || input.value;
            if (g('subpremise') && el('address2') && !el('address2').value) { el('address2').value = g('subpremise'); }
            el('city').value = g('locality') || g('sublocality') || g('neighborhood') || g('postal_town') || el('city').value;
            var st = g('administrative_area_level_1', true) || (g('country', true) === 'PR' ? 'PR' : '');
            if (st) { el('state').value = st; }
            el('zip').value = g('postal_code') || el('zip').value;
        });
    };
    </script>
    <script src="{{ asset('js/eco-places.js') }}?v={{ @filemtime(public_path('js/eco-places.js')) }}" data-key="{{ config('services.google_maps.key') }}" data-callback="bssPlaces" async defer></script>
    @endpush
@endif
