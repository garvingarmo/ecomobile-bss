<?php

namespace App\Payments;

use App\Models\Customer;
use App\Models\CustomerCard;
use App\Models\CustomerNote;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cards added through Stripe (docs/payments.md): the card is typed into Stripe's own field (Stripe Elements) and goes
 * from the browser to Stripe; the BSS creates the Stripe customer and a SetupIntent, then confirms the outcome with
 * Stripe before keeping the payment method (pm_…), the customer (cus_…), brand, last 4, expiry and billing ZIP.
 */
class StripeCards
{
    public function __construct(private Stripe $stripe) {}

    public static function usable(): bool
    {
        return app(Stripe::class)->configured() && (string) config('services.stripe.publishable_key') !== '' && (bool) config('services.stripe.enabled');
    }

    /** @return array{ok: bool, client_secret?: string, intent?: string, message?: string} */
    public function start(Customer $customer, int $userId, string $by): array
    {
        $account = (string) ($customer->account_number ?? $customer->id);
        $cus = CustomerCard::where('customer_id', $customer->id)->where('gateway', 'stripe')->latest('id')->first()?->customer_token;
        if (! $cus) {
            $c = $this->stripe->createCustomer($customer->name(), $customer->email, $account);
            if (! $c['ok'] || empty($c['data']['id'])) {
                return ['ok' => false, 'message' => 'Stripe did not create the customer: '.$c['error']];
            }
            $cus = (string) $c['data']['id'];
        }
        $si = $this->stripe->createSetupIntent($cus, $account);
        if (! $si['ok'] || empty($si['data']['client_secret'])) {
            return ['ok' => false, 'message' => 'Stripe did not start the card form: '.$si['error']];
        }
        Cache::put('stripe-card:'.$si['data']['id'], ['customer_id' => $customer->id, 'user_id' => $userId, 'by' => $by, 'cus' => $cus], now()->addMinutes(30));

        return ['ok' => true, 'client_secret' => (string) $si['data']['client_secret'], 'intent' => (string) $si['data']['id']];
    }

    /** The browser says Stripe saved the card: confirmed with Stripe (SetupIntent succeeded, our customer) before keeping it. */
    public function finish(string $intent, int $userId): array
    {
        $pending = preg_match('/^seti_[A-Za-z0-9]+$/', $intent) ? Cache::pull('stripe-card:'.$intent) : null;
        if (! $pending || (int) $pending['user_id'] !== $userId) {
            return ['ok' => false, 'message' => 'This card form has expired or was already used. Open Add a card again.', 'customer_id' => $pending['customer_id'] ?? null];
        }
        $si = $this->stripe->setupIntent($intent);
        $pm = (array) ($si['data']['payment_method'] ?? []);
        if (! $si['ok'] || ($si['data']['status'] ?? '') !== 'succeeded' || ($si['data']['customer'] ?? '') !== $pending['cus'] || empty($pm['id'])) {
            return ['ok' => false, 'customer_id' => $pending['customer_id'], 'message' => 'Stripe did not confirm the card ('.($si['error'] ?? ($si['data']['status'] ?? 'no status')).').'];
        }
        $card = (array) ($pm['card'] ?? []);
        $checks = trim(implode(' ', array_filter(['ZIP '.($card['checks']['address_postal_code_check'] ?? ''), 'CVV '.($card['checks']['cvc_check'] ?? '')], fn ($s) => ! str_ends_with($s, ' '))));
        $saved = DB::transaction(function () use ($pending, $pm, $card, $checks) {
            $first = ! CustomerCard::where('customer_id', $pending['customer_id'])->where('status', 'active')->exists();

            return CustomerCard::create(['customer_id' => $pending['customer_id'], 'gateway' => 'stripe', 'token' => (string) $pm['id'], 'customer_token' => $pending['cus'],
                'brand' => isset($card['brand']) ? ucfirst((string) $card['brand']) : null, 'last4' => $card['last4'] ?? null,
                'exp_month' => $card['exp_month'] ?? null, 'exp_year' => $card['exp_year'] ?? null,
                'name' => mb_substr((string) ($pm['billing_details']['name'] ?? ''), 0, 100) ?: null, 'billing_zip' => $pm['billing_details']['address']['postal_code'] ?? null,
                'is_primary' => $first, 'checks' => $checks ?: null, 'added_by' => mb_substr($pending['by'], 0, 150), 'verified_at' => now()]);
        });
        CustomerNote::create(['customer_id' => $pending['customer_id'], 'type' => 'billing', 'by' => $pending['by'],
            'body' => 'Card added: '.$saved->label().($saved->expires() ? ' exp '.$saved->expires() : '').' (Stripe'.($checks ? '; '.$checks : '').').']);

        return ['ok' => true, 'customer_id' => $pending['customer_id'], 'message' => 'Card added: '.$saved->label().($saved->expires() ? ', expires '.$saved->expires() : '').'.'];
    }
}
