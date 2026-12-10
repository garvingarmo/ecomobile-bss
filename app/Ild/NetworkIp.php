<?php

namespace App\Ild;

use App\Models\SupplierCall;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * NetworkIP (international calling), as the dealer portal's old connection called it (removed Nov 2026; dealerportal branch
 * archive/before-cleanup-2026-11, ILDController): a form POST to .../mobileopild/ with username, check = md5(check key +
 * account or phone number), customer, method and the method's fields; the answer is "key=value&..." where faultCode=0 is
 * success. Every call is kept in supplier_calls (supplier networkip), the check value masked. To be completed from
 * NetworkIP's full API documentation (requested by the owner, Dec 9 2026): PayGo / Promo reloads, number change.
 */
class NetworkIp
{
    public const DNIS_SET = 'ECOMOBILEAPI';

    /** Creating / linking PINs for BSS lines is switched on (and the keys are in). */
    public function enabled(): bool
    {
        return (bool) config('services.networkip.enabled') && $this->configured();
    }

    /** The keys are in: read-only look-ups work even while PIN creation is off. */
    public function configured(): bool
    {
        $c = (array) config('services.networkip');

        return ($c['username'] ?? '') !== '' && ($c['check_key'] ?? '') !== '' && ($c['customer'] ?? '') !== '';
    }

    /** @return array{ok: bool, fault: string, message: string, data: array<string, string>} */
    public function call(string $method, string $checkOn, array $fields, bool $stateChanging = false): array
    {
        $c = (array) config('services.networkip');
        $payload = ['username' => (string) $c['username'], 'check' => md5((string) $c['check_key'].$checkOn), 'method' => $method] + $fields;
        $start = microtime(true);
        try {
            $res = Http::asForm()->timeout(40)->post(rtrim((string) $c['base_url'], '/').'/', $payload);
            $body = (string) $res->body();
            $status = $res->status();
        } catch (Throwable $e) {
            $body = '';
            $status = 0;
            $why = 'no answer ('.mb_substr($e->getMessage(), 0, 120).')';
        }
        $data = [];
        foreach (explode('&', str_replace("\n", '&', trim($body))) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $data[trim($k)] ??= trim(urldecode($v));
        }
        $fault = (string) ($data['faultCode'] ?? '');
        $ok = $status >= 200 && $status < 300 && $fault === '0';
        $message = $ok ? 'OK' : ($why ?? (($data['faultString'] ?? '') ?: ($status ? 'HTTP '.$status : 'no answer')));
        try {
            $mask = fn (array $a) => array_map(fn ($v) => is_string($v) && strlen($v) >= 8 ? str_repeat('*', strlen($v) - 4).substr($v, -4) : $v,
                array_diff_key($a, ['check' => 1, 'username' => 1]));
            SupplierCall::create(['supplier' => 'networkip', 'operation' => $method, 'transaction_id' => 'nip-'.Str::uuid(), 'state_changing' => $stateChanging,
                'http_status' => $status ?: null, 'outcome' => $ok ? 'success' : ($status === 0 ? 'unknown' : 'failed'),
                'error_code' => $ok ? null : (mb_substr($fault, 0, 60) ?: null), 'error_message' => $ok ? null : mb_substr($message, 0, 500),
                'request' => $mask($payload), 'response' => $mask($data), 'response_full' => $data, 'duration_ms' => (int) round((microtime(true) - $start) * 1000)]);
        } catch (Throwable) {
            // the log is never a reason to fail the call
        }

        return ['ok' => $ok, 'fault' => $fault, 'message' => $message, 'data' => $data];
    }

    /** Read-only: the PIN registered to a phone number, with NetworkIP's answer. @return array{ok: bool, pin: ?string, message: string, data: array} */
    public function lookup(string $phone): array
    {
        // the number as 10 digits first; NetworkIP may hold it with the country code (1 + 10 digits), tried when not found
        foreach (array_unique([$phone, strlen($phone) === 10 ? '1'.$phone : $phone]) as $i => $form) {
            $r = $this->call('findPinByRegisteredPhoneNumber', $form, ['phoneNumber' => $form]);
            $pin = (string) ($r['data']['pin'] ?? '');
            $found = ['ok' => $r['ok'], 'pin' => $pin !== '' ? $pin : null, 'message' => $r['message'], 'data' => $r['data'], 'as' => $form];
            // an HTTP error or a found PIN ends it; "not found" tries the other form
            if ($pin !== '' || str_starts_with((string) $r['message'], 'HTTP') || ($r['data']['faultCode'] ?? '') === '') {
                return $found;
            }
            $first ??= $found;
        }

        return $first ?? $found;
    }

    /** The PIN registered to a phone number, or null. */
    public function findPin(string $phone): ?string
    {
        $r = $this->call('findPinByRegisteredPhoneNumber', $phone, ['phoneNumber' => $phone]);
        $pin = (string) ($r['data']['pin'] ?? '');

        return $r['ok'] && $pin !== '' ? $pin : null;
    }

    /** A new PIN account (the account number is the line's phone number, as EcoMobile set it up), on the standard rate plans. */
    public function createAccount(string $account): array
    {
        $c = (array) config('services.networkip');

        return $this->call('createAccount', $account, ['account' => $account, 'customer' => (string) $c['customer'], 'subCustomer' => (string) ($c['sub_customer'] ?? ''),
            'ildBalance' => 0, 'promoBalance' => 0, 'unlimitedBalance' => 0, 'pinStatus' => 'A', 'retailPlan' => 'PAYGo', 'dnisSet' => self::DNIS_SET,
            'reference1' => '', 'reference2' => '', 'ildRatePlan' => 'PAYGo', 'promoRatePlan' => 'Promo', 'unlimitedRatePlan' => 'Unlimited',
            'inboundUnlBalance' => 0, 'inboundUnlRatePlan' => 'PAYGo'], true);
    }

    /** Link a phone number to a PIN (the number the subscriber calls from). */
    public function register(string $pin, string $phone): array
    {
        return $this->call('addRegisteredPhoneNumber', $pin, ['pin' => $pin, 'customer' => (string) config('services.networkip.customer'), 'phoneNumber' => $phone,
            'securityCode' => '', 'dnisSet' => self::DNIS_SET], true);
    }

    /** A top-up on the PIN: kind unlimited / paygo / promo, with the transaction code and retail plan set per kind (Integrations). */
    public function reload(string $pin, string $kind, float $amount): array
    {
        $code = (string) config("services.networkip.trans_code_{$kind}", '');
        if ($code === '') {
            return ['ok' => false, 'fault' => 'not_set', 'message' => 'No NetworkIP transaction code is set for '.$kind.' top-ups yet (Settings > Integrations > NetworkIP).', 'data' => []];
        }

        return $this->call('requestAccountReload', $pin, ['account' => $pin, 'customer' => (string) config('services.networkip.customer'), 'dnisSet' => self::DNIS_SET,
            'adjustment' => number_format($amount, 2, '.', ''), 'transCode' => $code,
            'retailPlan' => ['unlimited' => 'Unlimited', 'paygo' => 'PAYGo', 'promo' => 'Promo'][$kind] ?? 'PAYGo'], true);
    }
}
