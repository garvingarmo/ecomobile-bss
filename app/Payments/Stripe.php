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
    public function request(string $method, string $path, array $params = []): array
    {
        try {
            $r = Http::withToken((string) config('services.stripe.secret_key'))->asForm()->acceptJson()
                ->timeout((int) config('services.stripe.timeout', 30))->connectTimeout(10)
                ->send(strtoupper($method), self::BASE.$path, strtoupper($method) === 'GET' ? ['query' => $params] : ['form_params' => $params]);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => null, 'data' => [], 'error' => 'No answer from Stripe ('.mb_substr($e->getMessage(), 0, 120).')'];
        }
        $data = (array) $r->json();

        return ['ok' => $r->successful(), 'status' => $r->status(), 'data' => $data,
            'error' => $r->successful() ? null : (string) ($data['error']['message'] ?? 'HTTP '.$r->status())];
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
