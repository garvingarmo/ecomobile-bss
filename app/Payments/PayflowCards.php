<?php

namespace App\Payments;

use App\Models\Customer;
use App\Models\CustomerCard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cards added through Payflow Pro (docs/payments.md): the card is typed into a form that posts straight to Payflow
 * (Transparent Redirect with a secure token), so the number and CVV never reach the BSS. Payflow verifies the card with a
 * $0 authorization and sends the browser back; the BSS confirms the result with Payflow (inquiry) and keeps the PNREF
 * (reference transactions), brand, last 4, expiry and billing ZIP.
 */
class PayflowCards
{
    public const BRANDS = ['0' => 'Visa', '1' => 'Mastercard', '2' => 'Discover', '3' => 'Amex', '4' => 'Diners', '5' => 'JCB'];

    public function __construct(private Payflow $payflow) {}

    public function postUrl(): string
    {
        return config('services.payflow.mode') === 'live' ? 'https://payflowlink.paypal.com' : 'https://pilot-payflowlink.paypal.com';
    }

    /** A one-time secure token for the card form (30 minutes). @return array{ok: bool, token?: string, token_id?: string, url?: string, message?: string} */
    public function start(Customer $customer, int $userId, string $by): array
    {
        if (! $this->payflow->configured()) {
            return ['ok' => false, 'message' => 'Payflow Pro is not set up (Settings > Integrations > Payflow Pro).'];
        }
        $id = Str::lower(Str::random(32));
        $return = route('payments.payflow.return');
        $r = $this->payflow->send(['TRXTYPE' => 'A', 'TENDER' => 'C', 'AMT' => '0.00', 'CURRENCY' => 'USD', 'CREATESECURETOKEN' => 'Y', 'SECURETOKENID' => $id,
            'SILENTTRAN' => 'TRUE', 'RETURNURL' => $return, 'ERRORURL' => $return, 'VERBOSITY' => 'HIGH',
            'COMMENT1' => 'EcoMobile account '.($customer->account_number ?? $customer->id), 'COMMENT2' => 'Card on file (BSS)']);
        if (! $r['ok'] || empty($r['data']['SECURETOKEN'])) {
            return ['ok' => false, 'message' => 'Payflow did not give a secure token: '.$r['message'].($r['result'] !== null ? ' (RESULT '.$r['result'].')' : '').'.'];
        }
        Cache::put('payflow-card:'.$id, ['customer_id' => $customer->id, 'user_id' => $userId, 'by' => $by], now()->addMinutes(30));

        return ['ok' => true, 'token' => $r['data']['SECURETOKEN'], 'token_id' => $id, 'url' => $this->postUrl()];
    }

    /**
     * Payflow's answer as the browser brings it back. Trusted only after the inquiry: the PNREF must be an approved
     * authorization on EcoMobile's account. The outcome is kept for the staff page (by token ID) and returned.
     *
     * @return array{ok: bool, message: string, customer_id: ?int, user_id: ?int, card_id?: int}
     */
    public function finish(array $answer): array
    {
        $id = (string) ($answer['SECURETOKENID'] ?? '');
        $pending = preg_match('/^[a-z0-9]{32}$/', $id) ? Cache::pull('payflow-card:'.$id) : null;
        $out = fn (bool $ok, string $msg, array $more = []) => tap(['ok' => $ok, 'message' => $msg, 'customer_id' => $pending['customer_id'] ?? null,
            'user_id' => $pending['user_id'] ?? null] + $more, fn ($o) => $id !== '' && $pending ? Cache::put('payflow-card-done:'.$id, $o, now()->addMinutes(30)) : null);
        if (! $pending) {
            return $out(false, 'This card form has expired or was already used. Open Add a card again.');
        }
        $pnref = (string) ($answer['PNREF'] ?? '');
        if (($answer['RESULT'] ?? '') !== '0' || $pnref === '') {
            return $out(false, 'Payflow did not accept the card: '.mb_substr((string) ($answer['RESPMSG'] ?? 'no answer'), 0, 120).' (RESULT '.($answer['RESULT'] ?? '?').').');
        }
        // the browser's answer is not trusted alone: ask Payflow about this PNREF
        $q = $this->payflow->send(['TRXTYPE' => 'I', 'TENDER' => 'C', 'ORIGID' => $pnref, 'VERBOSITY' => 'HIGH']);
        if (! $q['ok'] || (isset($q['data']['ORIGRESULT']) && $q['data']['ORIGRESULT'] !== '0')) {
            return $out(false, 'Payflow did not confirm the card verification ('.$q['message'].').');
        }
        $digits = preg_replace('/\D/', '', (string) ($q['data']['ACCT'] ?? $answer['ACCT'] ?? ''));
        $exp = preg_replace('/\D/', '', (string) ($q['data']['EXPDATE'] ?? $answer['EXPDATE'] ?? ''));
        $checks = trim(implode(' ', array_filter(['AVS ZIP '.($answer['AVSZIP'] ?? ''), 'CVV '.($answer['CVV2MATCH'] ?? '')], fn ($s) => ! str_ends_with($s, ' '))));
        $card = DB::transaction(function () use ($pending, $pnref, $digits, $exp, $answer, $checks) {
            $first = ! CustomerCard::where('customer_id', $pending['customer_id'])->where('status', 'active')->exists();

            return CustomerCard::create(['customer_id' => $pending['customer_id'], 'gateway' => 'payflow', 'token' => $pnref,
                'brand' => self::BRANDS[(string) ($answer['CARDTYPE'] ?? '')] ?? null, 'last4' => strlen($digits) >= 4 ? substr($digits, -4) : null,
                'exp_month' => strlen($exp) === 4 ? (int) substr($exp, 0, 2) : null, 'exp_year' => strlen($exp) === 4 ? 2000 + (int) substr($exp, 2, 2) : null,
                'name' => mb_substr(trim(($answer['BILLTOFIRSTNAME'] ?? '').' '.($answer['BILLTOLASTNAME'] ?? '')), 0, 100) ?: null,
                'billing_zip' => mb_substr((string) ($answer['BILLTOZIP'] ?? ''), 0, 10) ?: null, 'is_primary' => $first, 'checks' => $checks ?: null,
                'added_by' => mb_substr($pending['by'], 0, 150), 'verified_at' => now()]);
        });
        \App\Models\CustomerNote::create(['customer_id' => $pending['customer_id'], 'type' => 'billing', 'by' => $pending['by'],
            'body' => 'Card added: '.$card->label().($card->expires() ? ' exp '.$card->expires() : '').' (Payflow Pro, verified'.($checks ? '; '.$checks : '').').']);

        return $out(true, 'Card added: '.$card->label().($card->expires() ? ', expires '.$card->expires() : '').'.', ['card_id' => $card->id]);
    }
}
