<?php

namespace App\Payments;

use App\Billing\Wallet;
use App\Models\CardCharge;
use App\Models\CustomerCard;
use App\Models\CustomerNote;

/**
 * Charges a card on file of an account the BSS runs (owner, Dec 14 2026) into the account wallet, through its gateway:
 * Stripe (PaymentIntent, off session) or Payflow Pro (sale by reference). Each charge is recorded (card_charges), never
 * sent twice for the same reference; an unclear answer is kept as "unknown" and not credited. Refunds go back to the
 * card and are taken from the wallet.
 */
class CardCharges
{
    public function __construct(private Stripe $stripe, private Payflow $payflow, private Wallet $wallet) {}

    public static function enabledFor(string $gateway): bool
    {
        return match ($gateway) {
            'stripe' => (bool) config('services.stripe.enabled') && app(Stripe::class)->configured(),
            'payflow' => (bool) config('services.payflow.enabled') && app(Payflow::class)->configured(),
            default => false,
        };
    }

    /** @return array{ok: bool, message: string, charge?: CardCharge} */
    public function charge(CustomerCard $card, int $cents, string $reference, string $by, ?string $note = null): array
    {
        $card = $card->fresh() ?? $card;   // as stored (status, token)
        if ($card->status !== 'active' || ! in_array($card->gateway, ['stripe', 'payflow'], true)) {
            return ['ok' => false, 'message' => 'This card cannot be charged from the BSS.'];
        }
        if (! self::enabledFor($card->gateway)) {
            return ['ok' => false, 'message' => 'Card payments through '.(CustomerCard::GATEWAYS[$card->gateway] ?? $card->gateway).' are off (Settings > Integrations).'];
        }
        if ($card->expired()) {
            return ['ok' => false, 'message' => $card->label().' has expired.'];
        }
        if (CardCharge::where('reference', $reference)->exists()) {
            return ['ok' => false, 'message' => 'This payment was already sent (the same form twice). Check the card charges below.'];
        }
        $customer = $card->customer;
        $charge = CardCharge::create(['customer_id' => $customer->id, 'customer_card_id' => $card->id, 'gateway' => $card->gateway, 'reference' => $reference,
            'amount_cents' => $cents, 'status' => 'pending', 'note' => $note ? mb_substr($note, 0, 200) : null, 'by' => mb_substr($by, 0, 150)]);
        $what = 'EcoMobile account '.($customer->account_number ?? $customer->id);
        if ($card->gateway === 'stripe') {
            $r = $this->stripe->charge((string) $card->customer_token, (string) $card->token, $cents, $what, $reference);
            $status = $r['ok'] && ($r['data']['status'] ?? '') === 'succeeded' ? 'succeeded' : ($r['status'] === null || $r['status'] >= 500 ? 'unknown' : 'failed');
            $ref = (string) ($r['data']['id'] ?? $r['data']['error']['payment_intent']['id'] ?? '');
            $msg = $status === 'succeeded' ? 'Approved' : ($r['error'] ?? ('Stripe: '.($r['data']['status'] ?? 'not approved')));
        } else {
            $r = $this->payflow->saleByReference((string) $card->token, $cents, $what, $reference);
            $status = $r['ok'] ? 'succeeded' : ($r['result'] === null ? 'unknown' : 'failed');
            $ref = (string) ($r['data']['PNREF'] ?? '');
            $msg = $r['message'].($r['result'] !== null && ! $r['ok'] ? ' (RESULT '.$r['result'].')' : '');
        }
        $charge->update(['status' => $status, 'gateway_ref' => $ref ?: null, 'message' => mb_substr($msg, 0, 255)]);
        if ($status !== 'succeeded') {
            CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'by' => $charge->by,
                'body' => 'Card charge '.$this->money($cents).' on '.$card->label().' '.($status === 'unknown' ? 'unclear (no answer; not credited: check the gateway before charging again)' : 'declined').': '.$msg]);

            return ['ok' => false, 'message' => $status === 'unknown'
                ? 'No clear answer from the card processor: nothing was credited. Check the payment in '.(CustomerCard::GATEWAYS[$card->gateway]).' before charging again.'
                : 'The card was declined: '.$msg, 'charge' => $charge];
        }
        $entry = $this->wallet->credit($customer, $cents, 'payment', $charge->by, 'staff', 'card:'.$charge->id, null, 'card', 'Card '.$card->label().' ('.$ref.')'.($note ? ' · '.$note : ''));
        $charge->update(['wallet_entry_id' => $entry->id]);
        if ($card->gateway === 'payflow' && $ref !== '') {
            $card->update(['token' => $ref]);   // Payflow references last about a year: the newest approved sale keeps the card usable
        }
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'by' => $charge->by, 'body' => 'Card charged '.$this->money($cents).' on '.$card->label().' into the wallet ('.$ref.').']);
        app(\App\Notices\Notices::class)->payment($customer, $cents, $card->label(), 'charge-'.$charge->id, $ref ?: null);

        return ['ok' => true, 'message' => $this->money($cents).' charged to '.$card->label().' and added to the wallet.', 'charge' => $charge];
    }

    /** Refunds (part of) a charge to the card; the amount is taken from the wallet first (it must still be there). */
    public function refund(CardCharge $charge, int $cents, string $by, string $reason): array
    {
        if ($cents < 1 || $cents > $charge->refundable()) {
            return ['ok' => false, 'message' => 'At most '.$this->money($charge->refundable()).' of this charge can be refunded.'];
        }
        $customer = $charge->card->customer;
        try {
            $entry = $this->wallet->debit($customer, $cents, 'refund', $by, 'staff', 'card-refund:'.$charge->id.':'.($charge->refunded_cents + $cents), null, $reason);
        } catch (\App\Billing\InsufficientFunds) {
            return ['ok' => false, 'message' => 'The wallet has less than '.$this->money($cents).' left: the rest was already used for service.'];
        }
        $key = $charge->reference.'-'.($charge->refunded_cents + $cents);
        if ($charge->gateway === 'stripe') {
            $r = $this->stripe->refund((string) $charge->gateway_ref, $cents, $key);
            $ok = $r['ok'] && in_array($r['data']['status'] ?? '', ['succeeded', 'pending'], true);
            $msg = $ok ? 'Refund '.($r['data']['status'] ?? '') : (string) $r['error'];
        } else {
            $r = $this->payflow->credit((string) $charge->gateway_ref, $cents, $key);
            [$ok, $msg] = [$r['ok'], $r['message'].($r['ok'] ? '' : ' (RESULT '.$r['result'].')')];
        }
        if (! $ok) {
            $this->wallet->credit($customer, $cents, 'reversal', $by, 'staff', null, null, null, 'Refund not done by the card processor: amount put back (entry '.$entry->id.')');

            return ['ok' => false, 'message' => 'The card processor did not refund it: '.$msg];
        }
        $charge->increment('refunded_cents', $cents);
        app(\App\Notices\Notices::class)->refund($customer, $charge, $cents, 'refund-'.$charge->id.'-'.$charge->refunded_cents);
        CustomerNote::create(['customer_id' => $customer->id, 'type' => 'billing', 'by' => $by,
            'body' => 'Refunded '.$this->money($cents).' to '.$charge->card->label().' ('.$reason.'), taken from the wallet.']);

        return ['ok' => true, 'message' => $this->money($cents).' refunded to '.$charge->card->label().'.'];
    }

    private function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}
