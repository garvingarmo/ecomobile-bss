@extends('layouts.staff')
@section('title', 'Add a card')
@section('content')
    {{-- Stripe Elements (docs/payments.md): the card field is Stripe's own (an iframe), so the number and CVV go from the
         browser to Stripe; the BSS gets the SetupIntent ID and confirms it with Stripe. --}}
    <x-head title="Add a card" :lead="'For '.$customer->name().' · account '.$customer->accountLabel().'. The card is saved with Stripe for later charges; nothing is charged now.'"
        :back="route('staff.customers.show', [$customer, 'tab' => 'billing'])" back-label="Billing" />
    @if ($mode === 'test')<div class="msg warn">Stripe is in <b>test mode</b>: use a test card (e.g. 4242 4242 4242 4242, any future date, any CVC). Real cards are not charged.</div>@endif

    <x-section title="Card details" lead="Typed into Stripe's secure field. The BSS keeps only the card's brand, last 4 digits, expiry and Stripe's reference to charge it later.">
        <form method="post" action="{{ route('staff.cards.stripe-done') }}" id="stripe-card-form" data-key="{{ $key }}" data-secret="{{ $stripe['client_secret'] }}" autocomplete="off">@csrf
            <input type="hidden" name="intent" id="stripe-intent" value="">
            <div class="form-grid">
                <div class="field wide"><label for="holder">Name on card</label><input type="text" id="holder" name="holder" value="{{ $customer->name() }}" maxlength="60" required></div>
                <div class="field wide"><label>Card</label><div id="stripe-card" class="stripe-field"></div></div>
            </div>
            <p id="stripe-msg" class="err" role="status" aria-live="polite" style="min-height:1.2em"></p>
            <div class="form-foot"><button class="btn" type="submit">Save card</button>
                <a class="btn ghost" href="{{ route('staff.customers.show', [$customer, 'tab' => 'billing']) }}">Cancel</a></div>
        </form>
    </x-section>
@endsection
@push('scripts')
    <script src="https://js.stripe.com/v3/"></script>
    <script src="{{ asset('js/stripe-card.js') }}?v={{ filemtime(public_path('js/stripe-card.js')) }}"></script>
@endpush
