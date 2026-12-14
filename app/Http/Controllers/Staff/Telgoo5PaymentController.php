<?php

namespace App\Http\Controllers\Staff;

use App\Models\CallerVerification;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\CustomerNote;
use App\Models\Line;
use App\Payments\Telgoo5Cards;
use App\Telgoo5\Bridge;
use App\Telgoo5\Unavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Card payments and autopay of accounts run by Telgoo5 (owner, Dec 14 2026), all through Telgoo5's functions:
 * autopay on (set_autopay) / off (cancel_autopay); a card payment into the wallet (add_wallet, then optionally renew
 * from the wallet) or for a top-up add-on (add_topup). A saved card is used through Telgoo5's tokens; a typed card
 * passes through to Telgoo5 only (never stored, never put back in a form, masked in the call log). CSR Manager.
 */
class Telgoo5PaymentController
{
    public function autopayOn(Request $request, Customer $customer, Bridge $bridge): RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $back = $this->back($customer);
        $holder = Telgoo5Cards::holderLine($customer);
        $plan = trim((string) ($holder?->t5_data['plan_code'] ?? ''));
        if ($holder === null || $plan === '') {
            return $back->withErrors(['payment' => 'The account\'s main line or its Telgoo5 plan is not known: press Resync first.']);
        }
        [$pay, $error] = $this->payment($request, $customer);
        if ($error) {
            return $back->withErrors(['payment' => $error])->withInput($request->only(self::KEEP));
        }
        $r = $bridge->setAutopay((string) $holder->t5_enrollment_id, $plan, $pay, 'autopay:'.$customer->id.':'.now()->format('YmdHi'));
        if (! $r->ok()) {
            return $back->withErrors(['payment' => 'Telgoo5 did not turn autopay on: '.$r->message()])->withInput($request->only(self::KEEP));
        }
        $this->readAutopay($customer, $bridge);
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'by' => $this->by($request),
            'body' => 'Autopay turned on in Telgoo5 (plan '.$plan.', card •'.$pay['last4'].').']);

        return $back->with('ok', 'Autopay is on in Telgoo5, charged to card •'.$pay['last4'].'.');
    }

    public function autopayOff(Request $request, Customer $customer, Bridge $bridge): RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $holder = Telgoo5Cards::holderLine($customer);
        abort_if($holder === null, 404);
        $r = $bridge->cancelAutopay((string) $holder->t5_enrollment_id);
        if (! $r->ok()) {
            return $this->back($customer)->withErrors(['payment' => 'Telgoo5 did not cancel autopay: '.$r->message()]);
        }
        $this->readAutopay($customer, $bridge);
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'body' => 'Autopay cancelled in Telgoo5 ('.$d['reason'].').', 'by' => $this->by($request)]);

        return $this->back($customer)->with('ok', 'Autopay cancelled in Telgoo5.');
    }

    /** A card payment: money into the line's wallet (then renew if asked), or a top-up add-on. */
    public function pay(Request $request, Customer $customer, Bridge $bridge): RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $back = $this->back($customer);
        $d = $request->validate(['line' => ['required', 'integer'], 'what' => ['required', 'in:wallet,addon'], 'amount' => ['required_if:what,wallet', 'nullable', 'numeric', 'min:1', 'max:200'],
            'renew' => ['nullable', 'boolean'], 'addon' => ['required_if:what,addon', 'nullable', 'string', 'max:40'], 'ref' => ['required', 'string', 'max:80'], 'reason' => ['nullable', 'string', 'max:200']]);
        $line = Line::where('customer_id', $customer->id)->findOrFail((int) $d['line']);
        abort_unless($line->byTelgoo5() && $line->msisdn, 404);
        [$pay, $error] = $this->payment($request, $customer, $d['what'] === 'wallet');
        if ($error) {
            return $back->withErrors(['payment' => $error])->withInput($request->only(self::KEEP));
        }
        $by = $this->by($request).' (card payment'.(! empty($d['reason']) ? ': '.$d['reason'] : '').')';
        try {
            if ($d['what'] === 'wallet') {
                $cents = (int) round((float) $d['amount'] * 100);
                $r = $bridge->topUp((string) $line->msisdn, $cents, 'card:'.$d['ref'], $by, $line, $pay);
                $msg = $r['message'];
                if ($r['ok'] && ! empty($d['renew'])) {
                    $plan = \App\Models\Plan::where('kind', 'plan')->where('t5_plan_code', (string) ($line->fresh()->t5_data['plan_code'] ?? ''))->first();
                    $renew = $plan ? $bridge->changePlan((string) $line->msisdn, $plan, true, $by, $line) : ['ok' => false, 'message' => 'the line\'s plan is not in the BSS'];
                    $msg .= ' Renewal: '.($renew['ok'] ? $renew['message'] : 'not done ('.$renew['message'].'); the money stays in the wallet.');
                }
            } else {
                $addon = \App\Models\Plan::where('kind', 'addon')->where('code', $d['addon'])->firstOrFail();
                $r = $bridge->addTopup((string) $line->msisdn, $addon, false, 'card:'.$d['ref'], $by, $line, $pay);
                $msg = $r['message'];
            }
        } catch (Unavailable $e) {
            return $back->withErrors(['payment' => 'Telgoo5 did not answer: '.$e->getMessage()]);
        }
        CustomerNote::create(['customer_id' => $customer->id, 'line_id' => $line->id, 'type' => 'billing', 'by' => $this->by($request),
            'body' => ($r['ok'] ? 'Card payment' : 'Card payment not done').' on '.$line->numberLabel().' (card •'.$pay['last4'].'): '.$msg]);
        $request->session()->put('t5_topup_ref', 'staff-'.\Illuminate\Support\Str::uuid());   // a new form, a new payment

        return $r['ok'] ? $back->with('ok', $msg) : $back->withErrors(['payment' => $msg]);
    }

    private const KEEP = ['card', 'name_on_card', 'billing_address1', 'billing_address2', 'billing_city', 'billing_state', 'billing_zip', 'line', 'what', 'amount', 'addon'];

    /**
     * The card to charge: a saved Telgoo5 card (by its tokens) or a typed one, with the billing name and address.
     *
     * @return array{0: ?array, 1: ?string}
     */
    private function payment(Request $request, Customer $customer, bool $typedOnly = false): array
    {
        $b = $request->validate(['card' => ['required', 'regex:/^(new|\d{1,12})$/'], 'name_on_card' => ['required', 'string', 'max:60'], 'billing_address1' => ['required', 'string', 'max:100'],
            'billing_address2' => ['nullable', 'string', 'max:60'], 'billing_city' => ['required', 'string', 'max:60'], 'billing_state' => ['required', 'alpha', 'size:2'],
            'billing_zip' => ['required', 'regex:/^\\d{5}$/']]);
        $billing = ['name' => $b['name_on_card'], 'address1' => $b['billing_address1'], 'address2' => $b['billing_address2'] ?? null, 'city' => $b['billing_city'],
            'state' => $b['billing_state'], 'zip' => $b['billing_zip']];
        if ($b['card'] !== 'new') {
            if ($typedOnly) {
                return [null, 'Telgoo5 takes money into the wallet only from a card typed in (its API has no saved-card option there). Choose "New card".'];
            }
            $card = CustomerCard::where('customer_id', $customer->id)->where('gateway', 'telgoo5')->where('status', 'active')->find((int) $b['card']);
            $tokens = $card ? (array) json_decode((string) $card->customer_token, true) : [];
            if ($card === null) {
                return [null, 'That saved card was not found: press Resync and try again.'];
            }
            if (empty($tokens['payment'])) {
                return [null, 'Telgoo5 gave no payment token for '.$card->label().', so it cannot be charged from here. Choose "New card" and type it.'];
            }

            return [$billing + ['customer_token' => $tokens['customer'] ?? '', 'payment_token' => $tokens['payment'], 'type' => strtoupper((string) $card->brand),
                'month' => $card->exp_month ? (string) $card->exp_month : '', 'year' => $card->exp_year ? (string) $card->exp_year : '', 'last4' => $card->last4], null];
        }
        $c = $request->validate(['card_number' => ['required', 'string', 'max:23'], 'cvv' => ['required', 'regex:/^\\d{3,4}$/'],
            'expiration_month' => ['required', 'integer', 'between:1,12'], 'expiration_year' => ['required', 'integer', 'between:'.now()->year.','.(now()->year + 20)]]);
        $number = preg_replace('/\\D/', '', $c['card_number']);
        $type = Bridge::cardType($number);
        if ($type === null || ! Bridge::luhn($number)) {
            return [null, 'That card number is not valid (Visa, Mastercard, Amex or Discover). Check the digits.'];
        }
        if (($type === 'amex') !== (strlen($c['cvv']) === 4)) {
            return [null, $type === 'amex' ? 'An Amex security code has 4 digits.' : 'The security code has 3 digits.'];
        }
        if (\Illuminate\Support\Carbon::create((int) $c['expiration_year'], (int) $c['expiration_month'], 1)->endOfMonth()->isPast()) {
            return [null, 'That card has expired.'];
        }

        return [$billing + ['number' => $number, 'cvv' => $c['cvv'], 'month' => (string) $c['expiration_month'], 'year' => (string) $c['expiration_year'], 'last4' => substr($number, -4)], null];
    }

    private function readAutopay(Customer $customer, Bridge $bridge): void
    {
        foreach ($customer->lines()->get()->filter(fn (Line $l) => $l->byTelgoo5() && $l->t5_enrollment_id && in_array($l->status, ['active', 'suspended'], true))->take(10) as $l) {
            try {
                $l->forceFill(['t5_data' => ['autopay' => $bridge->autopay((string) $l->t5_enrollment_id)] + (array) $l->t5_data])->saveQuietly();
            } catch (Unavailable) {
                break;
            }
        }
    }

    private function back(Customer $customer): RedirectResponse
    {
        return redirect()->route('staff.customers.show', [$customer, 'tab' => 'billing']);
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
