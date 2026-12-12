@extends('layouts.staff')
@section('title', 'Add a card')
@section('content')
    {{-- The card goes straight to Payflow (Transparent Redirect with a secure token): this form posts to Payflow, not to the
         BSS, so the card number and CVV never reach the BSS. Payflow verifies the card ($0) and sends the browser back. --}}
    <x-head title="Add a card" :lead="'For '.$customer->name().' · account '.$customer->accountLabel().'. The card is checked with a $0 authorization; nothing is charged.'"
        :back="route('staff.customers.show', [$customer, 'tab' => 'billing'])" back-label="Billing" />
    @if ($mode === 'test')<div class="msg warn">Payflow Pro is in <b>test mode</b>: use a test card (e.g. 4111 1111 1111 1111). Real cards are not charged or kept.</div>@endif

    <x-section title="Card details" lead="Sent straight to the card processor over a secure connection. The BSS keeps only the card's brand, last 4 digits, expiry and a reference to charge it later.">
        <form method="post" action="{{ $form['url'] }}" autocomplete="off">
            <input type="hidden" name="SECURETOKEN" value="{{ $form['token'] }}">
            <input type="hidden" name="SECURETOKENID" value="{{ $form['token_id'] }}">
            <div class="form-grid">
                <div class="field"><label for="fn">First name on card</label><input type="text" id="fn" name="BILLTOFIRSTNAME" value="{{ $customer->first_name }}" maxlength="30" required autocomplete="cc-given-name"></div>
                <div class="field"><label for="ln">Last name on card</label><input type="text" id="ln" name="BILLTOLASTNAME" value="{{ $customer->last_name }}" maxlength="30" required autocomplete="cc-family-name"></div>
                <div class="field wide"><label for="acct">Card number</label><input type="text" id="acct" name="ACCT" inputmode="numeric" pattern="[0-9 ]{13,23}" maxlength="23" required autocomplete="cc-number"></div>
                <div class="field"><label for="exp">Expires (MMYY)</label><input type="text" id="exp" name="EXPDATE" inputmode="numeric" pattern="(0[1-9]|1[0-2])[0-9]{2}" maxlength="4" placeholder="MMYY" required autocomplete="cc-exp"></div>
                <div class="field"><label for="cvv">Security code (CVV)</label><input type="password" id="cvv" name="CVV2" inputmode="numeric" pattern="[0-9]{3,4}" maxlength="4" required autocomplete="off"></div>
                <div class="field wide"><label for="st">Billing street</label><input type="text" id="st" name="BILLTOSTREET" value="{{ $customer->address1 }}" maxlength="150" required></div>
                <div class="field"><label for="zip">Billing ZIP</label><input type="text" id="zip" name="BILLTOZIP" value="{{ $customer->zip }}" inputmode="numeric" maxlength="10" required></div>
            </div>
            <div class="form-foot"><button class="btn" type="submit">Verify and save card</button>
                <a class="btn ghost" href="{{ route('staff.customers.show', [$customer, 'tab' => 'billing']) }}">Cancel</a></div>
            <p class="hint">This form can be used once and expires in 30 minutes.</p>
        </form>
    </x-section>
@endsection
