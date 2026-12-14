<?php

namespace App\Billing;

use App\Models\CardCharge;
use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\Line;
use App\Models\LineEvent;
use App\Payments\CardCharges;
use App\Support\Settings;

/**
 * BSS autopay for accounts the BSS runs (owner, Dec 14 2026). Before a prepaid plan expires (Settings > Plans and
 * lifecycle: hours before), the account's main card is charged for what the wallet is short of for the lines due;
 * at expiry the line renews from the wallet as every renewal does (lines:suspend-expired). One try per account per
 * day: a declined card is tried again the next day until the line expires. Accounts run by Telgoo5 are left to
 * Telgoo5's own autopay.
 */
class Autopay
{
    public function __construct(private CardCharges $charges, private RenewalPrice $price) {}

    /** @return array{charged: int, covered: int, declined: int, no_card: int} */
    public function run(string $by = 'autopay'): array
    {
        $out = ['charged' => 0, 'covered' => 0, 'declined' => 0, 'no_card' => 0];
        $until = now()->addHours((int) Settings::get('plans.autopay_hours_before'));
        $customers = Customer::where('autopay', true)->where(fn ($q) => $q->whereNull('managed_by')->orWhere('managed_by', '!=', 'telgoo5'))->get();
        foreach ($customers as $c) {
            $due = $this->dueLines($c, $until);
            if ($due->isEmpty()) {
                continue;
            }
            // the renewals at autopay price (the plan's autopay discount): what the wallet will be debited at expiry
            $needed = (int) $due->sum(fn (Line $l) => $this->price->forLine($l, null, $l->plan->autopay_allowed !== false)['total']) - (int) $c->fresh()->wallet_cents;
            if ($needed <= 0) {
                $out['covered']++;   // the wallet already holds the renewals

                continue;
            }
            $reference = 'autopay-'.$c->id.'-'.now()->format('Ymd');
            if (CardCharge::where('reference', $reference)->exists()) {
                continue;   // tried today already
            }
            $card = self::card($c);
            if ($card === null) {
                $out['no_card']++;
                $this->flag($due, 'Autopay: no card can be charged (add a card, make it the main card, and switch its processor\'s card payments on).', $by);

                continue;
            }
            $r = $this->charges->charge($card, $needed, $reference, $by, 'Autopay: '.$due->map(fn (Line $l) => $l->number())->implode(', '));
            if ($r['ok']) {
                $out['charged']++;
                foreach ($due as $l) {
                    LineEvent::create(['line_id' => $l->id, 'event' => 'autopay', 'summary' => 'Autopay charged '.$card->label().' $'.number_format($needed / 100, 2).' for the renewal', 'by' => $by]);
                    if (str_starts_with((string) $l->attention, 'Autopay:')) {
                        $l->update(['attention' => null]);
                    }
                }
            } else {
                $out['declined']++;
                app(\App\Notices\Notices::class)->autopayFailed($c, $card, $needed, $due->first());
                $this->flag($due, 'Autopay: '.$card->label().' not charged on '.now()->format('M j').' ('.mb_substr($r['message'], 0, 120).'). Tried again tomorrow; the line renews only if the wallet holds the price at expiry.', $by);
            }
        }

        return $out;
    }

    /** Lines of the account due for renewal by $until: prepaid, in service, run by the BSS, on a plan that allows autopay. */
    public function dueLines(Customer $c, \DateTimeInterface $until)
    {
        return Line::with('plan')->where('customer_id', $c->id)->whereIn('status', ['active', 'hotlined'])->whereNotNull('paid_through')
            ->where('paid_through', '<=', $until)->where(fn ($q) => $q->whereNull('managed_by')->orWhere('managed_by', '!=', 'telgoo5'))->get()
            ->filter(fn (Line $l) => $l->plan && $l->plan->service_type !== 'postpaid' && $l->plan->autopay_allowed !== false)->values();
    }

    /** The card autopay charges: the account's main card on a processor whose card payments are on. */
    public static function card(Customer $c): ?CustomerCard
    {
        return CustomerCard::where('customer_id', $c->id)->where('status', 'active')->whereIn('gateway', ['stripe', 'payflow'])->orderByDesc('is_primary')->orderByDesc('id')->get()
            ->first(fn (CustomerCard $k) => CardCharges::enabledFor($k->gateway) && ! $k->expired());
    }

    private function flag($lines, string $why, string $by): void
    {
        foreach ($lines as $l) {
            $l->update(['attention' => mb_substr($why, 0, 255)]);
            LineEvent::create(['line_id' => $l->id, 'event' => 'autopay', 'summary' => mb_substr($why, 0, 255), 'by' => $by]);
        }
    }
}
