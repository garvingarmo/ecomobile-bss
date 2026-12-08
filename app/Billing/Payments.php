<?php

namespace App\Billing;

use App\Models\Customer;
use App\Models\Line;
use App\Models\Plan;

/**
 * Money into the account wallet for a new line (an activation's payment) and back out when the line did not activate.
 * Activations top up the line itself (owner's rule): the payment is credited, then the line's first period is debited
 * when its plan starts (LineService).
 */
final class Payments
{
    public function __construct(private readonly Wallet $wallet, private readonly RenewalPrice $price) {}

    /** The new line's payment, credited before it is activated. Returns the amount. */
    public function forNewLine(Customer $customer, Plan $plan, ?string $state, string $by, string $channel, string $reference, ?string $method = null): int
    {
        $existing = $customer->exists ? $customer->liveLines()->count() : 0;
        $q = $this->price->forNewLine($plan, $customer, $state, $existing);
        $this->wallet->credit($customer, $q['total'], 'payment', $by, $channel, $reference, null, $method ?? 'order', 'Payment for a new line ('.$plan->code.')');

        return $q['total'];
    }

    /**
     * The line did not activate (or was given up): the payment that is still in the wallet goes back out (the caller
     * refunds the payer). Only what was not spent on the line.
     */
    public function returnUnused(Customer $customer, ?Line $line, int $cents, string $by, string $channel, string $why): int
    {
        $spent = $line ? (int) \App\Models\WalletEntry::where('customer_id', $customer->id)->where('line_id', $line->id)->where('kind', 'debit')->sum('amount_cents')
            - (int) \App\Models\WalletEntry::where('customer_id', $customer->id)->where('line_id', $line->id)->where('type', 'reversal')->sum('amount_cents') : 0;
        $back = min($cents - max(0, $spent), $this->wallet->balance($customer));
        if ($back > 0) {
            $this->wallet->debit($customer, $back, 'refund_out', $by, $channel, null, $line?->id, $why);
        }

        return max(0, $back);
    }
}
