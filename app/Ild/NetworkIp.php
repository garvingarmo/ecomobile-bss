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
    public function call(string $method, string $checkOn, array $fields, bool $stateChanging = false, int $timeout = 40): array
    {
        $c = (array) config('services.networkip');
        $payload = ['username' => (string) $c['username'], 'check' => md5((string) $c['check_key'].$checkOn), 'method' => $method] + $fields;
        $start = microtime(true);
        try {
            $res = Http::asForm()->timeout($timeout)->post(rtrim((string) $c['base_url'], '/').'/', $payload);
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
        if (! $ok && isset(self::FAULTS[$fault])) {
            $message .= ' ('.$fault.': '.self::FAULTS[$fault].')';
        }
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

    /** NetworkIP's fault codes in words (Nitrogen API reference, Dec 2026). */
    /** Faults that mean this login may not do it (not that nothing was found). */
    public const NOT_ALLOWED = ['2000', '7001', '7012', '7018'];

    /** Each method's permission code (Nitrogen API reference), for "ask NetworkIP to grant …". */
    public const PERMISSIONS = ['findAccountByRegisteredPhoneNumber' => 'pnrGetPinDetail', 'findPinByRegisteredPhoneNumber' => 'pnrGetPinDetail',
        'getAccountDetails' => 'pnrGetPinDetail', 'createAccount' => 'apiBlackFriday', 'addRegisteredPhoneNumber' => 'pnrAddVirtualPin',
        'removeRegisteredPhoneNumber' => 'pnrDelVirtualPin', 'requestAccountReload' => 'apiReqAcctReload'];

    public const FAULTS = ['2000' => 'username or check key not accepted', '2054' => 'the PIN is terminated', '2057' => 'too many requests: blocked for about 30 minutes',
        '7001' => 'this login is not allowed to use this method', '7003' => 'a value was not accepted', '7012' => 'this login has no access to it (it belongs to another NetworkIP customer)',
        '7015' => 'not found', '7018' => 'it belongs to another NetworkIP customer', '7019' => 'no such PIN or account'];

    /**
     * Read-only: an account by its ID (getAccountDetails, check on the account). Tells whether this login can see an
     * account, e.g. one Telgoo5 made (7012 / 7018: another NetworkIP customer's).
     *
     * @return array{ok: bool, fault: string, message: string, data: array<string, string>}
     */
    public function account(string $account): array
    {
        return $this->call('getAccountDetails', $account, ['account' => $account, 'customer' => (string) config('services.networkip.customer'),
            'dnisSet' => self::DNIS_SET, 'subCustomer' => (string) config('services.networkip.sub_customer', '')]);
    }

    /**
     * Read-only: the account registered to a phone number (owner, Dec 10 2026: findAccountByRegisteredPhoneNumber returns
     * the account number, e.g. Telgoo5's NETIP ACCOUNT ID, with its balances), else the PIN it would use
     * (findPinByRegisteredPhoneNumber). The 10 digits first, then 1 + the 10 digits. 'pin' holds the account number found.
     *
     * @return array{ok: bool, pin: ?string, message: string, data: array, as?: string}
     */
    public function lookup(string $phone, int $timeout = 40): array
    {
        $c = (array) config('services.networkip');
        $first = null;
        foreach (array_unique([$phone, strlen($phone) === 10 ? '1'.$phone : $phone]) as $form) {
            foreach (['findAccountByRegisteredPhoneNumber', 'findPinByRegisteredPhoneNumber'] as $method) {
                $fields = ['phoneNumber' => $form] + ($method === 'findAccountByRegisteredPhoneNumber' ? ['customer' => (string) ($c['customer'] ?? ''), 'dnisSet' => self::DNIS_SET] : []);
                $r = $this->call($method, $form, $fields, false, $timeout);
                $id = (string) ($r['data']['account'] ?? ($r['data']['pin'] ?? ''));
                $found = ['ok' => $r['ok'], 'pin' => $id !== '' ? $id : null, 'message' => $r['message'], 'data' => $r['data'], 'as' => $form];
                // found, or no answer / not accepted (an HTTP error, a bad username / key): stop; "not found" tries the next way
                // not allowed (2000 login, 7001 / 7012 permission) is not "not found": no other try helps
                if ($id !== '' || str_starts_with((string) $r['message'], 'HTTP') || in_array(($r['data']['faultCode'] ?? ''), ['', '2000', '7001', '7012'], true)) {
                    return $found;
                }
                $first ??= $found;
            }
        }

        return $first;
    }

    /** The PIN registered to a phone number, or null. */
    public function findPin(string $phone): ?string
    {
        $r = $this->call('findPinByRegisteredPhoneNumber', $phone, ['phoneNumber' => $phone]);
        $pin = (string) ($r['data']['pin'] ?? '');

        return $r['ok'] && $pin !== '' ? $pin : null;
    }

    /** A new PIN account (the account number is the line's phone number, as EcoMobile set it up), on the standard rate plans. */
    public function createAccount(string $account, string $reference = ''): array
    {
        $c = (array) config('services.networkip');

        return $this->call('createAccount', $account, ['account' => $account, 'customer' => (string) $c['customer'], 'subCustomer' => (string) ($c['sub_customer'] ?? ''),
            'ildBalance' => 0, 'promoBalance' => 0, 'unlimitedBalance' => 0, 'pinStatus' => 'A', 'retailPlan' => 'PAYGo', 'dnisSet' => self::DNIS_SET,
            // the line's EcoMobile enrollment ID ties the account to the enrollment (owner, Dec 10 2026); 1-15 word characters
            'reference1' => substr(preg_replace('/\W/', '', $reference), 0, 15), 'reference2' => '', 'ildRatePlan' => 'PAYGo', 'promoRatePlan' => 'Promo', 'unlimitedRatePlan' => 'Unlimited',
            'inboundUnlBalance' => 0, 'inboundUnlRatePlan' => 'PAYGo'], true);
    }

    /** Link a phone number to a PIN (the number the subscriber calls from). */
    public function register(string $pin, string $phone): array
    {
        // the check is built on the phone number for this method (Nitrogen API reference)
        return $this->call('addRegisteredPhoneNumber', $phone, ['pin' => $pin, 'customer' => (string) config('services.networkip.customer'), 'phoneNumber' => $phone,
            'securityCode' => '', 'dnisSet' => self::DNIS_SET], true);
    }

    /** Unlink a phone number from a PIN (number change, deactivation); the account stays. */
    public function unregister(string $pin, string $phone): array
    {
        return $this->call('removeRegisteredPhoneNumber', $phone, ['pin' => $pin, 'customer' => (string) config('services.networkip.customer'),
            'dnisSet' => self::DNIS_SET, 'phoneNumber' => $phone, 'securityCode' => ''], true);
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
