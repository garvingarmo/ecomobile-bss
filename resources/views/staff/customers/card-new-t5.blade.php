@extends('layouts.staff')
@section('title', 'Add a card')
@section('content')
    {{-- An account run by Telgoo5 (owner, Dec 12 2026): the card is saved in Telgoo5 (add_card), which keeps it in the
         payment gateway. The card number and CVV pass through to Telgoo5 only: never stored in the BSS, never put back in
         the form, masked in the call log. --}}
    @php
        $a = $mailing ?? null;
        $v = fn (string $k, $d) => old($k, $d);
    @endphp
    <x-head title="Add a card" :lead="'For '.$customer->name().' · saved in Telgoo5 on line '.$holder->numberLabel().' (enrollment '.$holder->t5_enrollment_id.'). Telgoo5 keeps it with the payment processor; the BSS keeps only brand, last 4 and expiry.'"
        :back="route('staff.customers.show', [$customer, 'tab' => 'billing'])" back-label="Billing" />
    @error('card')<div class="msg bad">{{ $message }}</div>@enderror

    <x-section title="Card details">
        <form method="post" action="{{ route('staff.cards.t5.store', $customer) }}" autocomplete="off">@csrf
            <div class="form-grid">
                <div class="field wide"><label for="noc">Name on card</label><input type="text" id="noc" name="name_on_card" value="{{ $v('name_on_card', $customer->name()) }}" maxlength="60" required autocomplete="off"></div>
                <div class="field wide"><label for="num">Card number</label><input type="text" id="num" name="card_number" inputmode="numeric" pattern="[0-9 ]{13,23}" maxlength="23" required autocomplete="off"></div>
                <div class="field"><label for="mm">Expiry month</label><select id="mm" name="expiration_month" required><option value="">MM</option>@for ($m = 1; $m <= 12; $m++)<option value="{{ $m }}">{{ str_pad((string) $m, 2, '0', STR_PAD_LEFT) }}</option>@endfor</select></div>
                <div class="field"><label for="yy">Expiry year</label><select id="yy" name="expiration_year" required><option value="">YYYY</option>@for ($y = now()->year; $y <= now()->year + 15; $y++)<option value="{{ $y }}">{{ $y }}</option>@endfor</select></div>
                <div class="field"><label for="cvv">Security code (CVV)</label><input type="password" id="cvv" name="cvv" inputmode="numeric" pattern="[0-9]{3,4}" maxlength="4" required autocomplete="off"></div>
                <div class="field wide"><label for="a1">Billing street</label><input type="text" id="a1" name="billing_address1" value="{{ $v('billing_address1', $a->address1 ?? $customer->address1) }}" maxlength="100" required></div>
                <div class="field"><label for="a2">Apt / unit</label><input type="text" id="a2" name="billing_address2" value="{{ $v('billing_address2', $a->address2 ?? $customer->address2) }}" maxlength="60"></div>
                <div class="field"><label for="ci">City</label><input type="text" id="ci" name="billing_city" value="{{ $v('billing_city', $a->city ?? $customer->city) }}" maxlength="60" required></div>
                <div class="field"><label for="stt">State</label><input type="text" id="stt" name="billing_state" value="{{ $v('billing_state', $a->state ?? $customer->state) }}" maxlength="2" required style="text-transform:uppercase"></div>
                <div class="field"><label for="zp">ZIP</label><input type="text" id="zp" name="billing_zip" value="{{ $v('billing_zip', $a->zip ?? $customer->zip) }}" inputmode="numeric" maxlength="5" required></div>
                <div class="field wide checks"><label><input type="checkbox" name="is_primary" value="1" @checked(old('is_primary'))> Make it the main card</label></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit" data-confirm="Save this card in Telgoo5?">Save card in Telgoo5</button>
                <a class="btn ghost" href="{{ route('staff.customers.show', [$customer, 'tab' => 'billing']) }}">Cancel</a></div>
            <p class="hint">Saving a card does not turn autopay on and charges nothing.</p>
        </form>
    </x-section>
@endsection
