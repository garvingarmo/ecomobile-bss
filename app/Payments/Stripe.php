<?php

namespace App\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Stripe's API (owner, Dec 12 2026): cards are tokens (customer cus_…, payment method pm_…); a card number never
 * reaches the BSS. This first part: the connection and its test. Keys in Settings > Integrations > Stripe.
 */
class Stripe
{
    public const BASE = 'https://api.stripe.com/v1';

    public function configured(): bool
    {
        return (string) config('services.stripe.secret_key') !== '';
    }

    /** 'live' or 'test', from the secret key. */
    public function mode(): ?string
    {
        $k = (string) config('services.stripe.secret_key');

        return match (true) {
            str_starts_with($k, 'sk_live_') || str_starts_with($k, 'rk_live_') => 'live',
            str_starts_with($k, 'sk_test_') || str_starts_with($k, 'rk_test_') => 'test',
            default => null,
        };
    }

    /** @return array{ok: bool, status: ?int, data: array, error: ?string} */
    public function request(string $method, string $path, array $params = [], ?string $idempotencyKey = null): array
    {
        try {
            $r = Http::withToken((string) config('services.stripe.secret_key'))->asForm()->acceptJson()
                ->withHeaders($idempotencyKey ? ['Idempotency-Key' => $idempotencyKey] : [])
                ->timeout((int) config('services.stripe.timeout', 30))->connectTimeout(10)
                ->send(strtoupper($method), self::BASE.$path, strtoupper($method) === 'GET' ? ['query' => $params] : ['form_params' => $params]);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => null, 'data' => [], 'error' => 'No answer from Stripe ('.mb_substr($e->getMessage(), 0, 120).')'];
        }
        $data = (array) $r->json();

        return ['ok' => $r->successful(), 'status' => $r->status(), 'data' => $data,
            'error' => $r->successful() ? null : (string) ($data['error']['message'] ?? 'HTTP '.$r->status())];
    }

    /** A Stripe customer for an EcoMobile account (cards are attached to it). */
    public function createCustomer(string $name, ?string $email, string $account): array
    {
        return $this->request('POST', '/customers', array_filter(['name' => $name, 'email' => $email, 'description' => 'EcoMobile account '.$account,
            'metadata' => ['account' => $account]]), 'cus-'.$account);
    }

    /** A SetupIntent: the card typed into Stripe's own field is saved for later charges (off session), nothing charged. */
    public function createSetupIntent(string $customer, string $account): array
    {
        return $this->request('POST', '/setup_intents', ['customer' => $customer, 'usage' => 'off_session', 'payment_method_types' => ['card'],
            'metadata' => ['account' => $account]]);
    }

    public function setupIntent(string $id): array
    {
        return $this->request('GET', '/setup_intents/'.rawurlencode($id), ['expand' => ['payment_method']]);
    }

    /** Charges a saved card now (PaymentIntent, confirmed off session). The idempotency key stops a double charge. */
    public function charge(string $customer, string $paymentMethod, int $cents, string $description, string $key): array
    {
        return $this->request('POST', '/payment_intents', ['amount' => $cents, 'currency' => 'usd', 'customer' => $customer, 'payment_method' => $paymentMethod,
            'off_session' => 'true', 'confirm' => 'true', 'description' => $description, 'metadata' => ['reference' => $key]], 'pi-'.$key);
    }

    public function refund(string $paymentIntent, int $cents, string $key): array
    {
        return $this->request('POST', '/refunds', ['payment_intent' => $paymentIntent, 'amount' => $cents], 're-'.$key);
    }

    /** Read-only: the account's balance (Stripe accepts the key) and whether the key is live or test. */
    public function test(): array
    {
        if (! $this->configured()) {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Enter the secret key (sk_live_… or sk_test_…).'];
        }
        $r = $this->request('GET', '/balance');
        if (! $r['ok']) {
            return ['tone' => 'bad', 'title' => $r['status'] === 401 ? 'Key not accepted' : 'Refused', 'detail' => 'Stripe: '.$r['error'].'.'];
        }
        $mode = ($r['data']['livemode'] ?? null) === true ? 'live' : (($r['data']['livemode'] ?? null) === false ? 'test' : ($this->mode() ?? '?'));
        $missing = array_filter(['publishable key' => config('services.stripe.publishable_key'), 'webhook signing secret' => config('services.stripe.webhook_secret')], fn ($v) => (string) $v === '');

        return ['tone' => 'ok', 'title' => 'Connected ('.$mode.' mode)', 'detail' => 'Stripe accepted the secret key ('.$mode.' mode).'
            .($missing ? ' Still to enter: '.implode(', ', array_keys($missing)).'.' : '')
            .(config('services.stripe.enabled') ? '' : ' Card payments through Stripe are off.')];
    }
}
