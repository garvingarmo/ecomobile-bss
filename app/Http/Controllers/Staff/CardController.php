<?php

namespace App\Http\Controllers\Staff;

use App\Models\CallerVerification;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\CustomerNote;
use App\Payments\PayflowCards;
use App\Payments\Telgoo5Cards;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** A customer's cards (docs/payments.md): added through Payflow's secure form, kept as tokens; main card; removed. */
class CardController
{
    public function create(Request $request, Customer $customer, PayflowCards $cards): View|RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        // an account run by Telgoo5: the card goes to Telgoo5 (add_card), never to Payflow directly (owner, Dec 12 2026)
        if (Telgoo5Cards::applies($customer)) {
            $holder = Telgoo5Cards::holderLine($customer);
            if ($holder === null || ! app(\App\Telgoo5\Bridge::class)->on()) {
                return redirect()->route('staff.customers.show', [$customer, 'tab' => 'billing'])->withErrors(['card' => $holder === null
                    ? 'This account has no Telgoo5 line to keep the card on.' : 'The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).']);
            }

            return view('staff.customers.card-new-t5', ['customer' => $customer, 'holder' => $holder, 'mailing' => $customer->addresses()->where('kind', 'mailing')->first()]);
        }
        // accounts the BSS runs: Stripe when it is on, else Payflow (docs/payments.md)
        if (\App\Payments\StripeCards::usable()) {
            $st = app(\App\Payments\StripeCards::class)->start($customer, $request->user()->id, $this->by($request));
            if (! $st['ok']) {
                return redirect()->route('staff.customers.show', [$customer, 'tab' => 'billing'])->withErrors(['card' => $st['message']]);
            }
            $request->attributes->set('csp.stripe', true);   // Stripe's script and secure field (SecurityHeaders)

            return view('staff.customers.card-new-stripe', ['customer' => $customer, 'stripe' => $st, 'key' => (string) config('services.stripe.publishable_key'),
                'mode' => app(\App\Payments\Stripe::class)->mode() ?? 'test']);
        }
        $s = $cards->start($customer, $request->user()->id, $this->by($request));
        if (! $s['ok']) {
            return redirect()->route('staff.customers.show', [$customer, 'tab' => 'billing'])->withErrors(['card' => $s['message']]);
        }
        // this page's form posts to Payflow, not to the BSS (SecurityHeaders reads this)
        $request->attributes->set('csp.form-action', parse_url($s['url'], PHP_URL_SCHEME).'://'.parse_url($s['url'], PHP_URL_HOST));

        return view('staff.customers.card-new', ['customer' => $customer, 'form' => $s, 'mode' => config('services.payflow.mode') === 'live' ? 'live' : 'test']);
    }

    /**
     * Saves a card on a Telgoo5 account through Telgoo5 (add_card). The card number and CVV pass through to Telgoo5 only:
     * never stored, never put back in a form (bootstrap/app.php dontFlash), masked in the call log.
     */
    public function storeT5(Request $request, Customer $customer, \App\Telgoo5\Bridge $bridge, Telgoo5Cards $cards): RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $keep = ['name_on_card', 'billing_address1', 'billing_address2', 'billing_city', 'billing_state', 'billing_zip', 'is_primary'];
        $d = $request->validate(['card_number' => ['required', 'string', 'max:23'], 'cvv' => ['required', 'regex:/^\d{3,4}$/'],
            'expiration_month' => ['required', 'integer', 'between:1,12'], 'expiration_year' => ['required', 'integer', 'between:'.now()->year.','.(now()->year + 20)],
            'name_on_card' => ['required', 'string', 'max:60'], 'billing_address1' => ['required', 'string', 'max:100'], 'billing_address2' => ['nullable', 'string', 'max:60'],
            'billing_city' => ['required', 'string', 'max:60'], 'billing_state' => ['required', 'alpha', 'size:2'], 'billing_zip' => ['required', 'regex:/^\d{5}$/'],
            'is_primary' => ['nullable', 'boolean']]);
        $back = fn (string $why) => redirect()->route('staff.cards.new', $customer)->withInput($request->only($keep))->withErrors(['card' => $why]);
        $number = preg_replace('/\D/', '', $d['card_number']);
        $type = \App\Telgoo5\Bridge::cardType($number);
        if ($type === null || ! \App\Telgoo5\Bridge::luhn($number)) {
            return $back('That card number is not valid (Visa, Mastercard, Amex or Discover). Check the digits.');
        }
        if (($type === 'amex') !== (strlen($d['cvv']) === 4)) {
            return $back($type === 'amex' ? 'An Amex security code has 4 digits.' : 'The security code has 3 digits.');
        }
        if (\Illuminate\Support\Carbon::create((int) $d['expiration_year'], (int) $d['expiration_month'], 1)->endOfMonth()->isPast()) {
            return $back('That card has expired.');
        }
        $holder = Telgoo5Cards::holderLine($customer);
        abort_if($holder === null, 404);
        $r = $bridge->addCard((string) $holder->t5_enrollment_id, ['number' => $number, 'cvv' => $d['cvv'], 'month' => (string) $d['expiration_month'],
            'year' => (string) $d['expiration_year'], 'name' => $d['name_on_card'], 'address1' => $d['billing_address1'], 'address2' => $d['billing_address2'] ?? null,
            'city' => $d['billing_city'], 'state' => $d['billing_state'], 'zip' => $d['billing_zip'], 'primary' => (bool) ($d['is_primary'] ?? false)],
            'card:'.$customer->id.':'.substr($number, -4).':'.now()->format('YmdHi'));
        unset($number, $d['card_number'], $d['cvv']);
        if (! $r->ok()) {
            return $back('Telgoo5 did not save the card: '.$r->message());
        }
        $l4 = substr(preg_replace('/\D/', '', (string) $request->input('card_number')), -4);
        try {
            $cards->sync($customer, $this->by($request));
        } catch (\App\Telgoo5\Unavailable) {
        }
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'by' => $this->by($request),
            'body' => 'Card added in Telgoo5: '.ucfirst($type).' •'.$l4.' exp '.str_pad((string) $request->input('expiration_month'), 2, '0', STR_PAD_LEFT).'/'.substr((string) $request->input('expiration_year'), -2).'.']);

        return redirect()->route('staff.customers.show', [$customer, 'tab' => 'billing'])->with('ok', 'Card saved in Telgoo5: '.ucfirst($type).' •'.$l4.'.');
    }

    /** Stripe saved the card (the page's script says so): confirmed with Stripe, then kept. */
    public function stripeDone(Request $request, \App\Payments\StripeCards $cards): RedirectResponse
    {
        $d = $request->validate(['intent' => ['required', 'string', 'max:80']]);
        $o = $cards->finish($d['intent'], (int) $request->user()->id);
        if (! $o['customer_id']) {
            return redirect()->route('staff.customers')->withErrors(['card' => $o['message']]);
        }

        return redirect()->route('staff.customers.show', [$o['customer_id'], 'tab' => 'billing'])->with($o['ok'] ? 'ok' : 'warn', $o['message']);
    }

    /** Charges a card on file of an account the BSS runs into its wallet (Stripe or Payflow). */
    public function charge(Request $request, Customer $customer, \App\Payments\CardCharges $charges): RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['card' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'min:1', 'max:500'], 'note' => ['nullable', 'string', 'max:200'], 'ref' => ['required', 'string', 'max:60']]);
        $card = CustomerCard::findOrFail((int) $d['card']);
        $this->mine($customer, $card);
        $r = $charges->charge($card, (int) round((float) $d['amount'] * 100), 'chg-'.$customer->id.'-'.preg_replace('/[^A-Za-z0-9-]/', '', $d['ref']), $this->by($request), $d['note'] ?? null);
        $request->session()->put('card_charge_ref', (string) \Illuminate\Support\Str::uuid());   // a new form, a new charge

        return redirect()->route('staff.customers.show', [$customer, 'tab' => 'billing'])->with($r['ok'] ? 'ok' : 'warn', $r['message']);
    }

    public function refund(Request $request, Customer $customer, \App\Models\CardCharge $charge, \App\Payments\CardCharges $charges): RedirectResponse
    {
        abort_unless($charge->customer_id === $customer->id, 404);
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'reason' => ['required', 'string', 'min:3', 'max:200']]);
        $r = $charges->refund($charge, (int) round((float) $d['amount'] * 100), $this->by($request), $d['reason']);

        return redirect()->route('staff.customers.show', [$customer, 'tab' => 'billing'])->with($r['ok'] ? 'ok' : 'warn', $r['message']);
    }

    /** Payflow sends the browser back here (no staff session: a cross-site post). The outcome is confirmed with Payflow. */
    public function payflowReturn(Request $request, PayflowCards $cards): RedirectResponse
    {
        $answer = array_map(fn ($v) => is_string($v) ? mb_substr($v, 0, 200) : '', $request->only(['RESULT', 'RESPMSG', 'PNREF', 'SECURETOKENID', 'ACCT', 'EXPDATE',
            'CARDTYPE', 'AVSZIP', 'CVV2MATCH', 'BILLTOFIRSTNAME', 'BILLTOLASTNAME', 'BILLTOZIP']));
        $cards->finish($answer);

        return redirect()->route('staff.cards.done', ['id' => preg_replace('/[^a-z0-9]/', '', (string) ($answer['SECURETOKENID'] ?? '')) ?: 'none']);
    }

    /** Back on the staff session: the outcome of the card form. */
    public function done(Request $request, string $id): RedirectResponse
    {
        $o = Cache::get('payflow-card-done:'.$id);
        if (! $o || (int) $o['user_id'] !== (int) $request->user()->id) {
            return redirect()->route('staff.customers')->withErrors(['card' => 'The card form\'s answer was not found (expired, or opened by someone else). Check the customer\'s Billing tab.']);
        }

        return redirect()->route('staff.customers.show', [$o['customer_id'], 'tab' => 'billing'])->with($o['ok'] ? 'ok' : 'warn', $o['message']);
    }

    public function primary(Request $request, Customer $customer, CustomerCard $card): RedirectResponse
    {
        $this->mine($customer, $card);
        $this->mustBeVerified($request, $customer);
        if ($card->gateway === 'telgoo5') {
            $r = app(\App\Telgoo5\Bridge::class)->makeCardPrimary((string) Telgoo5Cards::holderLine($customer)?->t5_enrollment_id, (string) $card->t5_card_id);
            if (! $r->ok()) {
                return back()->withErrors(['card' => 'Telgoo5 did not make it the main card: '.$r->message()]);
            }
            $this->t5Sync($customer);
            CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'body' => 'Main card in Telgoo5: '.$card->label().'.', 'by' => $this->by($request)]);

            return back()->with('ok', $card->label().' is now the main card in Telgoo5.');
        }
        DB::transaction(function () use ($customer, $card) {
            CustomerCard::where('customer_id', $customer->id)->update(['is_primary' => false]);
            $card->update(['is_primary' => true]);
        });
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'body' => 'Main card: '.$card->label().'.', 'by' => $this->by($request)]);

        return back()->with('ok', $card->label().' is now the main card.');
    }

    public function remove(Request $request, Customer $customer, CustomerCard $card): RedirectResponse
    {
        $this->mine($customer, $card);
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        if ($card->gateway === 'telgoo5') {
            if (Telgoo5Cards::autopayUses($customer, $card)) {
                return back()->withErrors(['card' => $card->label().' is the card Telgoo5\'s autopay charges: change the autopay card or cancel autopay first.']);
            }
            $r = app(\App\Telgoo5\Bridge::class)->removeCard((string) Telgoo5Cards::holderLine($customer)?->t5_enrollment_id, (string) $card->t5_card_id);
            if (! $r->ok()) {
                return back()->withErrors(['card' => 'Telgoo5 did not remove the card: '.$r->message()]);
            }
            $this->t5Sync($customer);
            CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'body' => 'Card removed in Telgoo5: '.$card->label().' ('.$d['reason'].').', 'by' => $this->by($request)]);

            return back()->with('ok', $card->label().' removed in Telgoo5.');
        }
        $card->update(['status' => 'removed', 'is_primary' => false, 'removed_at' => now(), 'removed_by' => $this->by($request)]);
        if ($next = CustomerCard::where('customer_id', $customer->id)->where('status', 'active')->latest('id')->first()) {
            if (! CustomerCard::where('customer_id', $customer->id)->where('status', 'active')->where('is_primary', true)->exists()) {
                $next->update(['is_primary' => true]);
            }
        }
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'body' => 'Card removed: '.$card->label().' ('.$d['reason'].').', 'by' => $this->by($request)]);

        return back()->with('ok', $card->label().' removed.');
    }

    private function t5Sync(Customer $customer): void
    {
        try {
            app(Telgoo5Cards::class)->sync($customer);
        } catch (\App\Telgoo5\Unavailable) {
        }
    }

    private function mine(Customer $customer, CustomerCard $card): void
    {
        abort_unless($card->customer_id === $customer->id && $card->status === 'active', 404);
    }

    private function mustBeVerified(Request $request, Customer $customer): void
    {
        abort_unless(CallerVerification::current($customer, $request->user()) !== null, 403, 'Verify the caller first.');
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
