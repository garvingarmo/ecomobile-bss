<?php

namespace App\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * PayPal Payflow Pro (owner, Dec 12 2026: EcoMobile's own account, the gateway Telgoo5 charges cards through). Name-value
 * requests over HTTPS; a card on file is used again through reference transactions (ORIGID = an earlier PNREF), so no
 * card number or CVV is kept. This first part: the connection and its test. Keys in Settings > Integrations > Payflow Pro.
 */
class Payflow
{
    /** Never written anywhere (logs, errors): login and card fields. */
    public const PRIVATE = ['PWD', 'ACCT', 'CVV2', 'EXPDATE', 'SWIPE', 'USER', 'VENDOR', 'PARTNER'];

    public function configured(): bool
    {
        return (string) config('services.payflow.vendor') !== '' && (string) config('services.payflow.password') !== '';
    }

    public function url(): string
    {
        return config('services.payflow.mode') === 'live' ? 'https://payflowpro.paypal.com' : 'https://pilot-payflowpro.paypal.com';
    }

    /** Name-value pairs with length tags (NAME[len]=value), so any character is safe. */
    public static function encode(array $fields): string
    {
        return implode('&', array_map(fn ($k, $v) => $k.'['.strlen((string) $v).']='.$v, array_keys($fields), $fields));
    }

    /** @return array<string, string> */
    public static function decode(string $body): array
    {
        $out = [];
        while ($body !== '') {
            if (! preg_match('/^([^=\[&]+)(?:\[(\d+)\])?=/', $body, $m)) {
                break;
            }
            $body = substr($body, strlen($m[0]));
            if (isset($m[2]) && $m[2] !== '') {
                $out[$m[1]] = substr($body, 0, (int) $m[2]);
                $body = ltrim(substr($body, (int) $m[2]), '&');
            } else {
                $end = strpos($body, '&');
                $out[$m[1]] = $end === false ? $body : substr($body, 0, $end);
                $body = $end === false ? '' : substr($body, $end + 1);
            }
        }

        return $out;
    }

    /** @return array{ok: bool, result: ?string, message: string, data: array<string, string>} */
    public function send(array $fields, ?string $requestId = null): array
    {
        $login = ['PARTNER' => (string) (config('services.payflow.partner') ?: 'PayPal'), 'VENDOR' => (string) config('services.payflow.vendor'),
            'USER' => (string) (config('services.payflow.user') ?: config('services.payflow.vendor')), 'PWD' => (string) config('services.payflow.password')];
        try {
            $r = Http::withHeaders(['Content-Type' => 'text/namevalue', 'X-VPS-REQUEST-ID' => $requestId ?? (string) Str::uuid(),
                'X-VPS-CLIENT-TIMEOUT' => (string) config('services.payflow.timeout', 45)])
                ->timeout((int) config('services.payflow.timeout', 45) + 5)->connectTimeout(10)
                ->withBody(self::encode($login + $fields), 'text/namevalue')->post($this->url());
        } catch (ConnectionException $e) {
            return ['ok' => false, 'result' => null, 'message' => 'No answer from Payflow ('.mb_substr($e->getMessage(), 0, 120).')', 'data' => []];
        }
        $data = array_diff_key(self::decode(trim($r->body())), array_flip(self::PRIVATE));
        $result = $data['RESULT'] ?? null;

        return ['ok' => $result === '0', 'result' => $result, 'message' => $data['RESPMSG'] ?? ('HTTP '.$r->status()), 'data' => $data];
    }

    /** Charges a card on file again: a sale by reference (ORIGID = the card's PNREF). The request ID stops a double charge. */
    public function saleByReference(string $pnref, int $cents, string $comment, string $key): array
    {
        return $this->send(['TRXTYPE' => 'S', 'TENDER' => 'C', 'ORIGID' => $pnref, 'AMT' => number_format($cents / 100, 2, '.', ''), 'CURRENCY' => 'USD',
            'COMMENT1' => mb_substr($comment, 0, 128), 'VERBOSITY' => 'HIGH'], substr(hash('sha256', 'sale-'.$key), 0, 32));
    }

    /** Refunds (part of) a sale: a credit against its PNREF. */
    public function credit(string $salePnref, int $cents, string $key): array
    {
        return $this->send(['TRXTYPE' => 'C', 'TENDER' => 'C', 'ORIGID' => $salePnref, 'AMT' => number_format($cents / 100, 2, '.', ''), 'VERBOSITY' => 'HIGH'],
            substr(hash('sha256', 'credit-'.$key), 0, 32));
    }

    /**
     * Read-only login check: a $0 authorization with no card. Payflow checks the login first (RESULT 1 = login refused,
     * 26 = vendor not known); any other answer (e.g. 23 invalid account number) means the login was accepted. No card,
     * no charge, nothing kept.
     */
    public function test(): array
    {
        if (! $this->configured()) {
            return ['tone' => 'bad', 'title' => 'Keys missing', 'detail' => 'Enter the vendor and the API user password (and the API user if it differs from the vendor).'];
        }
        $r = $this->send(['TRXTYPE' => 'A', 'TENDER' => 'C', 'AMT' => '0.00', 'COMMENT1' => 'EcoMobile BSS connection test']);
        $mode = config('services.payflow.mode') === 'live' ? 'live' : 'test';
        if ($r['result'] === null) {
            return ['tone' => 'bad', 'title' => 'No answer', 'detail' => $r['message'].'.'];
        }
        if (in_array($r['result'], ['1', '26'], true)) {
            return ['tone' => 'bad', 'title' => 'Login refused', 'detail' => 'Payflow ('.$mode.'): '.$r['message'].' (RESULT '.$r['result'].'). Check partner, vendor, API user and password'
                .($mode === 'test' ? ', and that the account works in test mode (pilot)' : '').'.'];
        }

        return ['tone' => 'ok', 'title' => 'Connected ('.$mode.' mode)', 'detail' => 'Payflow accepted the login ('.$mode.' mode; the empty test was answered "'.$r['message'].'", RESULT '.$r['result'].', as expected without a card).'
            .(config('services.payflow.enabled') ? '' : ' Card payments through Payflow Pro are off.')];
    }
}
