<?php

namespace App\Telgoo5;

use App\Models\Line;
use App\Models\LineEvent;
use App\Models\SensitiveAccess;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The Telgoo5 bridge (docs/telgoo5-bridge.md): the BSS answers for customers that Telgoo5 still runs by asking Telgoo5, with
 * the same requests the dealer portal sends, and passes actions through. Telgoo5 wins when it and the BSS disagree.
 *
 * Which lines go through here: when the bridge is on, a line marked managed_by telgoo5 (or of a customer marked so), and
 * a number the BSS does not have yet (Telgoo5 customers not loaded yet). Everything else stays on the BSS's own path.
 *
 * Owner's rules kept: a top-up goes only to an account that is Dispatched, Active or Suspend; the first top-up (Dispatched)
 * goes to the line itself, a renewal of a family member goes to the family's main line; the BSS never pushes an
 * account to Active; one Telgoo5 call at a time (Client).
 */
class Bridge
{
    public function __construct(private Client $t5)
    {
    }

    public function on(): bool
    {
        return $this->t5->enabled();
    }

    /** Does this line (null: a number the BSS does not have) go through Telgoo5? */
    public function routes(?Line $line): bool
    {
        if (! $this->on()) {
            return false;
        }

        return $line === null || $line->managed_by === 'telgoo5' || $line->customer?->managed_by === 'telgoo5';
    }

    /**
     * customer_info (with the family) by mdn, sim or enrollment_id; null when Telgoo5 has no such customer.
     *
     * @param  array{mdn?: string, sim?: string, enrollment_id?: string}  $by
     *
     * @throws Unavailable when Telgoo5 did not answer
     */
    public function info(array $by, ?int $timeout = null, int $wait = 120): ?array
    {
        $r = $this->t5->call('/customer', array_merge(['action' => 'customer_info', 'order_by_type' => 'DESC', 'enrollment_id' => '', 'mdn' => '',
            'sim' => '', 'email' => '', 'zip_code' => '', 'dob' => '', 'ssn_last_four' => '', 'get_child_detail' => 'Y', 'get_parent_detail' => 'Y',
            'external_transaction_id' => self::txId('CI')], $by), $timeout ?? 40, false, $wait);
        if (! $r->ok() && $r->noAnswer()) {
            throw new Unavailable($r->message());
        }
        $row = $r->ok() ? (array) ($r->get('data.0') ?? []) : [];

        return $row && ! empty($row['enrollment_id']) ? json_decode(json_encode($row), true) : null;
    }

    /**
     * Telgoo5's autopay on a line (check_autopay; owner, Dec 12 2026: the BSS showed Off while Telgoo5 had it on).
     * Read only. on false with a note when Telgoo5 has none ("No Record Found").
     *
     * @return array{on: bool, card: ?string, next: ?string, amount_cents: ?int, payment: ?string, plan: ?string, note: ?string, checked: string}
     */
    public function autopay(string $enrollment, int $timeout = 12, int $wait = 5): array
    {
        $r = $this->t5->call('/autopay', ['action' => 'check_autopay', 'enrollment_id' => $enrollment, 'external_transaction_id' => self::txId('AC')], $timeout, false, $wait);
        if (! $r->ok() && $r->noAnswer()) {
            throw new Unavailable($r->message());
        }
        $out = ['on' => false, 'card' => null, 'next' => null, 'amount_cents' => null, 'payment' => null, 'plan' => null, 'note' => null, 'checked' => now()->toIso8601String()];
        if (! $r->ok()) {
            return ['note' => mb_substr($r->message(), 0, 120)] + $out;
        }
        // documented as data.plan {...}; also read data itself, a list, or any other key, whatever the shape
        $data = json_decode(json_encode($r->get('data') ?? []), true);
        $candidates = [];
        $walk = function ($v, string $kind, int $depth) use (&$walk, &$candidates) {
            if (! is_array($v) || $depth > 3) {
                return;
            }
            if (array_key_exists('autopay_status', $v) || array_key_exists('is_autopay', $v) || array_key_exists('autopay', $v) && ! is_array($v['autopay'])) {
                $candidates[] = [$kind, $v];
            }
            foreach ($v as $k => $sub) {
                $walk($sub, is_string($k) ? $k : $kind, $depth + 1);
            }
        };
        $walk(is_array($data) ? $data : [], 'plan', 0);
        foreach ($candidates as [$kind, $a]) {
            $flag = strtoupper(trim((string) ($a['autopay_status'] ?? $a['is_autopay'] ?? $a['autopay'] ?? '')));
            if (in_array($flag, ['Y', 'YES', '1', 'TRUE', 'ACTIVE', 'ON'], true)) {
                $amount = $a['total_pay_amount'] ?? $a['plan_amount'] ?? $a['amount'] ?? null;

                return ['on' => true, 'card_id' => isset($a['card_id']) ? (string) $a['card_id'] : null,
                    'card' => ($l4 = preg_replace('/\D/', '', (string) ($a['card_last_four_digit'] ?? $a['last_four'] ?? ''))) !== '' ? substr(str_pad($l4, 4, '0', STR_PAD_LEFT), -4) : null,
                    'next' => ($n = trim((string) ($a['next_autopay_date'] ?? $a['next_date'] ?? ''))) !== '' ? $n : null,
                    'amount_cents' => is_numeric($amount) ? (int) round((float) $amount * 100) : null,
                    'payment' => ($p = trim((string) ($a['payment_type'] ?? ''))) !== '' ? $p : null,
                    'plan' => ($p = trim((string) ($a['plan_name'] ?? ''))) !== '' ? $p.($kind !== 'plan' && ! is_numeric($kind) ? ' ('.$kind.')' : '') : null] + $out;
            }
        }
        // off: say what Telgoo5 answered (field names and the autopay flags only), so a wrong reading shows
        $out['note'] = $candidates
            ? 'Telgoo5: autopay_status '.implode(', ', array_map(fn ($c) => (string) ($c[1]['autopay_status'] ?? $c[1]['is_autopay'] ?? $c[1]['autopay'] ?? '?'), $candidates))
            : 'Telgoo5 answered without an autopay status ('.mb_substr($r->message(), 0, 40).'; fields: '.mb_substr(implode(', ', is_array($data) ? array_keys($data) : []), 0, 80).')';

        return $out;
    }

    /**
     * The cards Telgoo5 keeps for an account (saved_card_list), masked: Telgoo5's card ID, last 4, type, expiry, main
     * card, expired, and Telgoo5's gateway tokens when it gives them. Never a full number.
     *
     * @return list<array{id: ?string, last4: ?string, type: ?string, expires: ?string, exp_month: ?int, exp_year: ?int, primary: bool, expired: bool, customer_token: ?string, payment_token: ?string}>
     */
    public function cards(string $enrollment): array
    {
        $r = $this->t5->call('/cards', ['action' => 'saved_card_list', 'enrollment_id' => $enrollment, 'external_transaction_id' => self::txId('CL')], 12, false, 5);
        if (! $r->ok() && $r->noAnswer()) {
            throw new Unavailable($r->message());
        }
        if (! $r->ok()) {
            return [];   // "No Record Found": no card on file
        }
        $data = (array) json_decode(json_encode($r->get('data') ?? []), true);
        $list = isset($data['card_list']) ? (array) $data['card_list'] : (array_is_list($data) ? $data : array_values(array_filter($data, 'is_array')));
        $cards = [];
        foreach ($list as $c) {
            if (! is_array($c)) {
                continue;
            }
            $num = (string) ($c['card_last_four_digit'] ?? $c['last_four'] ?? $c['card_number'] ?? $c['masked_card_number'] ?? '');
            $digits = preg_replace('/\D/', '', $num);
            $month = (string) ($c['expiry_month'] ?? $c['exp_month'] ?? $c['expiration_month'] ?? $c['card_expiry_month'] ?? '');
            $year = (string) ($c['expiry_year'] ?? $c['exp_year'] ?? $c['expiration_year'] ?? $c['card_expiry_year'] ?? '');
            if (($month === '' || $year === '') && preg_match('#^(\d{1,2})\s*/\s*(\d{2,4})$#', trim((string) ($c['expiry_date'] ?? $c['card_expiry'] ?? $c['expiration_date'] ?? '')), $m)) {
                [$month, $year] = [$m[1], $m[2]];
            }
            $yy = $year !== '' ? (strlen($year) === 2 ? 2000 + (int) $year : (int) $year) : null;
            $cards[] = ['id' => isset($c['id']) ? (string) $c['id'] : (isset($c['card_id']) ? (string) $c['card_id'] : null),
                'last4' => $digits !== '' ? substr($digits, -4) : null, 'type' => trim((string) ($c['card_type'] ?? $c['type'] ?? '')) ?: null,
                'expires' => $month !== '' && $yy ? str_pad($month, 2, '0', STR_PAD_LEFT).'/'.substr((string) $yy, -2) : null,
                'exp_month' => $month !== '' ? (int) $month : null, 'exp_year' => $yy,
                'primary' => strtoupper((string) ($c['is_primary'] ?? '')) === 'Y', 'expired' => strtoupper((string) ($c['is_expired'] ?? '')) === 'Y',
                'customer_token' => ($t = trim((string) ($c['customer_token'] ?? ''))) !== '' ? $t : null,
                'payment_token' => ($t = trim((string) ($c['payment_token'] ?? ''))) !== '' ? $t : null];
        }

        return $cards;
    }

    public const CARD_TYPES = ['visa' => 'VISA', 'mastercard' => 'MASTERCARD', 'discover' => 'DISCOVER', 'amex' => 'AMEX'];

    /** The card's brand from its number (Visa 4, Mastercard 51-55 / 2221-2720, Amex 34 / 37, Discover 6011 / 65 / 644-649). */
    public static function cardType(string $number): ?string
    {
        $n = preg_replace('/\D/', '', $number);

        return match (true) {
            (bool) preg_match('/^4\d{12}(\d{3}){0,2}$/', $n) => 'visa',
            (bool) preg_match('/^(5[1-5]\d{14}|2(2[2-9][1-9]|2[3-9]\d|[3-6]\d\d|7[01]\d|720)\d{12})$/', $n) => 'mastercard',
            (bool) preg_match('/^3[47]\d{13}$/', $n) => 'amex',
            (bool) preg_match('/^(6011\d{12}|65\d{14}|64[4-9]\d{13})$/', $n) => 'discover',
            default => null,
        };
    }

    /** Luhn check of a card number (typing mistakes are caught before anything is sent). */
    public static function luhn(string $number): bool
    {
        $n = preg_replace('/\D/', '', $number);
        $sum = 0;
        foreach (str_split(strrev($n)) as $i => $d) {
            $d = (int) $d * ($i % 2 ? 2 : 1);
            $sum += $d > 9 ? $d - 9 : $d;
        }

        return $n !== '' && $sum % 10 === 0;
    }

    /**
     * Saves a card on the Telgoo5 account (add_card; owner, Dec 12 2026: cards of Telgoo5 accounts go through Telgoo5).
     * The card number and CVV pass through to Telgoo5 only: the call log masks them and nothing else keeps them.
     *
     * @param  array{number: string, cvv: string, month: string, year: string, name: string, address1: string, address2: ?string, city: string, state: string, zip: string, primary: bool}  $card
     */
    public function addCard(string $enrollment, array $card, string $reference): Result
    {
        $type = self::cardType($card['number']);

        return $this->t5->call('/cards', ['action' => 'add_card', 'enrollment_id' => $enrollment, 'card_type' => self::CARD_TYPES[$type] ?? '',
            'card_number' => preg_replace('/\D/', '', $card['number']), 'cvv' => $card['cvv'], 'expiration_month' => str_pad($card['month'], 2, '0', STR_PAD_LEFT),
            'expiration_year' => strlen($card['year']) === 2 ? '20'.$card['year'] : $card['year'], 'name_on_card' => $card['name'],
            'billing_address1' => $card['address1'], 'billing_address2' => (string) ($card['address2'] ?? ''), 'billing_city' => $card['city'],
            'billing_state' => strtoupper($card['state']), 'billing_zip' => $card['zip'], 'is_primary' => $card['primary'] ? 'Y' : 'N',
            'external_transaction_id' => self::txId('AD', $reference)], 60, true);
    }

    /**
     * Telgoo5's card payment fields (payment_method CREDIT_CARD) for a typed card (number, cvv, month, year) or a saved
     * card (Telgoo5's customer_token / payment_token), with the name and billing address. Passed through only.
     *
     * @param  array{number?: ?string, cvv?: ?string, month?: ?string, year?: ?string, type?: ?string, customer_token?: ?string, payment_token?: ?string, name: string, address1: string, address2?: ?string, city: string, state: string, zip: string}  $pay
     */
    public static function cardFields(array $pay): array
    {
        $number = preg_replace('/\D/', '', (string) ($pay['number'] ?? ''));
        $type = $number !== '' ? (self::CARD_TYPES[self::cardType($number)] ?? '') : strtoupper((string) ($pay['type'] ?? ''));

        return array_merge(['payment_method' => 'CREDIT_CARD', 'card_type' => $type, 'card_number' => $number, 'cvv' => (string) ($pay['cvv'] ?? ''),
            'expiration_month' => ($pay['month'] ?? '') !== '' ? str_pad((string) $pay['month'], 2, '0', STR_PAD_LEFT) : '',
            'expiration_year' => (string) ($pay['year'] ?? ''), 'name_on_card' => $pay['name'], 'billing_address1' => $pay['address1'],
            'billing_address2' => (string) ($pay['address2'] ?? ''), 'billing_city' => $pay['city'], 'billing_state' => strtoupper($pay['state']), 'billing_zip' => $pay['zip']],
            ! empty($pay['payment_token']) ? ['customer_token' => (string) ($pay['customer_token'] ?? ''), 'payment_token' => (string) $pay['payment_token']] : []);
    }

    private static function last4(array $pay): string
    {
        return (string) ($pay['last4'] ?? substr(preg_replace('/\D/', '', (string) ($pay['number'] ?? '')), -4));
    }

    /**
     * Turns Telgoo5's autopay on for the account (set_autopay, PLAN, on the plan of the account's holder line), charged to
     * a saved card (its tokens) or a typed card. check_authorization Y: Telgoo5 checks the card first.
     */
    public function setAutopay(string $enrollment, string $planCode, array $pay, string $reference): Result
    {
        return $this->t5->call('/autopay', array_merge(['action' => 'set_autopay', 'enrollment_id' => $enrollment, 'autopay_type' => 'PLAN', 'plan_code' => $planCode,
            'no_of_month' => null, 'check_authorization' => 'Y', 'customer_token' => '', 'payment_token' => ''], self::cardFields($pay),
            ['external_transaction_id' => self::txId('SA', $reference)]), 60, true);
    }

    public function cancelAutopay(string $enrollment): Result
    {
        return $this->t5->call('/autopay', ['action' => 'cancel_autopay', 'enrollment_id' => $enrollment, 'autopay_type' => 'PLAN', 'external_transaction_id' => self::txId('CA')], 40, true);
    }

    /** Makes a saved card the main card (update_card with only its card ID: the documented way, no card data). */
    public function makeCardPrimary(string $enrollment, string $cardId): Result
    {
        return $this->t5->call('/cards', ['action' => 'update_card', 'enrollment_id' => $enrollment, 'card_id' => $cardId, 'card_type' => '', 'card_number' => '',
            'cvv' => '', 'expiration_month' => '', 'expiration_year' => '', 'name_on_card' => '', 'billing_state' => '', 'billing_city' => '', 'billing_zip' => '',
            'billing_address1' => '', 'billing_address2' => '', 'is_primary' => 'Y', 'external_transaction_id' => self::txId('UC')], 40, true);
    }

    public function removeCard(string $enrollment, string $cardId): Result
    {
        return $this->t5->call('/cards', ['action' => 'remove_card', 'enrollment_id' => $enrollment, 'card_id' => $cardId, 'external_transaction_id' => self::txId('RC')], 40, true);
    }

    /** The carrier's live status and balances (line_inquiry). @return array{status: string, renews: ?string, data_kb: ?float}|null */
    public function live(string $enrollment): ?array
    {
        $r = $this->t5->call('/customer', ['action' => 'line_inquiry', 'enrollment_id' => $enrollment, 'external_transaction_id' => self::txId('LI')], 40);
        if (! $r->ok()) {
            return null;
        }
        $q = (array) ($r->get('data') ?? []);
        $b = (array) ($q['BALANCE_INQ'] ?? []);

        return ['status' => trim((string) ($q['LINE_INQ']['ACCOUNTSTATUS'] ?? ($b['ACCOUNTSTATUS'] ?? ''))),
            'renews' => self::date($b['NEXT_RENEWAL'] ?? null), 'data_kb' => is_numeric($b['DATA'] ?? null) ? (float) $b['DATA'] : null,
            'activated' => self::date($q['LINE_INQ']['ACTIVATIONDATE'] ?? null), 'talk' => $b['TALK'] ?? null, 'text' => $b['TEXT'] ?? null, 'mdn' => trim((string) ($q['LINE_INQ']['MDN'] ?? ($q['MDN'] ?? '')))];
    }

    /** The carrier's status in plain words, as the dealer portal (CustomerLookup::liveWord): wording and case vary. */
    public static function liveWord(string $s): string
    {
        $u = strtoupper(trim($s));

        return match (true) {
            $u === '' => '–',
            str_starts_with($u, 'A') => 'Active',
            str_starts_with($u, 'S') || str_contains($u, 'HOTLINE') => 'Suspended',
            str_starts_with($u, 'D') || str_starts_with($u, 'C') => 'Deactivated',
            default => trim($s),
        };
    }

    /** A line found by number: Telgoo5's record, compared with the BSS line when there is one. */
    public function lookup(string $number, ?Line $line = null): ?array
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d !== null && $line !== null) {
            $this->compare($line, $d);
        }

        return $d;
    }

    /**
     * The line as the BSS API shows any line (same keys as App\Api\Neutral::line), from Telgoo5's record, plus the balance
     * Telgoo5 holds and the family. No internal names (the caller passes texts through Neutral::text).
     */
    public function view(array $d, ?Line $line = null): array
    {
        $e = strtoupper((string) ($d['enrollment_id'] ?? ''));
        $mdn = self::ten((string) ($d['mdn'] ?? ''));
        $parent = self::ten((string) ($d['parent_info']['telephone_number'] ?? ''));
        $children = array_values(array_filter(array_map(fn ($c) => self::ten((string) (((array) $c)['mdn'] ?? '')), (array) ($d['child_info'] ?? []))));
        $money = fn ($v) => is_numeric($v) ? (int) round((float) $v * 100) : null;

        return ['enrollment_id' => $line?->enrollment_id, 'legacy_enrollment_id' => $e !== '' ? $e : $line?->t5_enrollment_id,
            'number' => $mdn, 'former_number' => null, 'status' => self::status($d), 'network' => self::network((string) ($d['carrier'] ?? '')),
            'plan' => $line?->plan?->code, 'plan_name' => trim((string) ($d['plan_name'] ?? '')) ?: null,
            'paid_through' => self::date($d['plan_expiry_date'] ?? null), 'hotlined' => false, 'wifi_calling' => $line?->wifi_calling,
            'iccid' => self::iccid($d), 'imei' => preg_replace('/\D/', '', (string) ($d['esn_number'] ?? '')) ?: null,
            'account' => $line?->customer?->account_number, 'activated_at' => self::date($d['approved_date'] ?? null),
            'port' => null, 'attention' => null,
            'balance_cents' => $money($d['wallet_balance'] ?? null), 'renewal_cents' => $money($d['bill_to_customer'] ?? null),
            'family' => $parent !== '' && $parent !== $mdn ? ['main' => $parent, 'is_main' => false]
                : ($children ? ['main' => $mdn, 'is_main' => true, 'members' => $children] : null)];
    }

    /** Telgoo5's account status in the BSS's line statuses. */
    public static function status(array $d): string
    {
        $disc = strtoupper(trim((string) ($d['is_disconnected'] ?? ''))) === 'Y' || ! in_array(trim((string) ($d['disconnection_date'] ?? '')), ['', '0000-00-00', '0000-00-00 00:00:00'], true);
        $s = strtolower(trim((string) ($d['status'] ?? '')));

        // the account's status wins: Telgoo5 keeps an old disconnection date (and is_disconnected) after a reconnection
        // (owner, Dec 10 2026: 2066604952 Active in Telgoo5, shown deactivated); the date only decides when the status is not in service
        return match (true) {
            $s === 'active' => 'active',
            in_array($s, ['suspend', 'suspended'], true) => 'suspended',
            $s === 'dispatched' => 'pending_payment',
            $disc => 'deactivated',
            in_array($s, ['inactive', 'cancelled', 'canceled', 'disconnected', 'deactivated'], true) => 'deactivated',
            (bool) preg_match('/pend|port|process|approv/', $s) => 'activating',
            default => 'unknown',
        };
    }

    /**
     * Compare a BSS line with Telgoo5's record (Telgoo5 wins): the differences are kept on the line for staff to take
     * Telgoo5's values with one click. Nothing is changed in Telgoo5 or in the line's own fields here.
     *
     * @return array<string, array{0: mixed, 1: mixed}> field => [BSS, Telgoo5]
     */
    public function compare(Line $line, array $d): array
    {
        $t = $this->fields($d);
        $b = ['status' => $line->status, 'paid_through' => $line->paid_through?->toDateString(), 'iccid' => $line->iccid, 'imei' => $line->imei];
        $diff = [];
        foreach ($t as $k => $v) {
            if ($v !== null && $v !== '' && (string) $v !== (string) ($b[$k] ?? '')) {
                $diff[$k] = [$b[$k] ?? null, $v];
            }
        }
        $line->forceFill(['t5_checked_at' => now(), 't5_diff' => $diff ?: null,
            't5_enrollment_id' => $line->t5_enrollment_id ?: (strtoupper((string) ($d['enrollment_id'] ?? '')) ?: null)])->saveQuietly();

        return $diff;
    }

    /** Staff: read Telgoo5 again and put its values on the BSS line (Telgoo5 wins). Returns a message. */
    public function takeTelgoo5(Line $line, string $by): string
    {
        $d = $line->t5_enrollment_id ? $this->info(['enrollment_id' => $line->t5_enrollment_id]) : $this->info(['mdn' => (string) $line->msisdn]);
        if ($d === null) {
            return 'Telgoo5 has no customer for this line; nothing changed.';
        }
        $before = ['status' => $line->status, 'paid_through' => $line->paid_through?->toDateString(), 'iccid' => $line->iccid, 'imei' => $line->imei];
        $t = array_filter($this->fields($d), fn ($v) => $v !== null && $v !== '' && $v !== 'unknown');
        $changes = array_filter($t, fn ($v, $k) => (string) $v !== (string) ($before[$k] ?? ''), ARRAY_FILTER_USE_BOTH);
        if (isset($changes['paid_through'])) {
            $changes['paid_through'] = \Illuminate\Support\Carbon::parse($changes['paid_through'])->endOfDay();
        }
        $line->forceFill($changes + ['t5_checked_at' => now(), 't5_diff' => null,
            't5_enrollment_id' => $line->t5_enrollment_id ?: strtoupper((string) $d['enrollment_id'])])->save();
        if ($changes) {
            LineEvent::create(['line_id' => $line->id, 'event' => 'synced', 'summary' => 'Updated from Telgoo5: '.implode(', ', array_keys($changes)),
                'detail' => ['before' => array_intersect_key($before, $changes), 'after' => array_map(fn ($v) => (string) $v, $changes)], 'by' => $by]);
        }

        return $changes ? 'Updated from Telgoo5: '.implode(', ', array_keys($changes)).'.' : 'Already the same as Telgoo5.';
    }

    /**
     * Money onto a line run by Telgoo5 (add_wallet, CASH; the caller was paid). Gate and target as the owner's rules say.
     * $reference makes Telgoo5's transaction ID: the same reference is never applied twice.
     *
     * @return array{ok: bool, unknown?: bool, code?: string, message: string, info?: array}
     */
    public function topUp(string $number, int $cents, string $reference, string $by, ?Line $line = null, ?array $pay = null): array
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return ['ok' => false, 'code' => 'not_found', 'message' => 'No line with this number.'];
        }
        $gate = fn (array $x) => in_array(strtolower(trim((string) ($x['status'] ?? ''))), ['dispatched', 'active', 'suspend', 'suspended'], true)
            && ! in_array(self::status($x), ['deactivated'], true);
        if (! $gate($d)) {
            return ['ok' => false, 'code' => 'invalid', 'message' => self::status($d) === 'deactivated'
                ? 'This line\'s service has ended. It must be reconnected before a top-up (not available here yet).'
                : 'This line cannot be topped up now (it is '.(trim((string) ($d['status'] ?? '')) ?: 'unknown').').'];
        }
        $target = $d;
        $parent = self::ten((string) ($d['parent_info']['telephone_number'] ?? ''));
        // a renewal of a family member goes to the family's main line; the first top-up (Dispatched) goes to the line itself
        if (strtolower(trim((string) $d['status'])) !== 'dispatched' && $parent !== '' && $parent !== self::ten((string) $d['mdn'])) {
            $target = $this->info(['mdn' => $parent]);
            if ($target === null || ! $gate($target)) {
                return ['ok' => false, 'code' => 'invalid', 'message' => 'The family\'s main line cannot take the renewal now; nothing was charged.'];
            }
        }
        $r = $this->t5->call('/wallet', array_merge(['action' => 'add_wallet', 'enrollment_id' => strtoupper((string) $target['enrollment_id']),
            'amount' => number_format($cents / 100, 2, '.', ''), 'payment_method' => 'CASH', 'card_type' => '', 'card_number' => '', 'cvv' => '',
            'expiration_month' => '', 'expiration_year' => '', 'name_on_card' => '', 'billing_state' => '', 'billing_city' => '', 'billing_zip' => '',
            'billing_address1' => '', 'billing_address2' => ''], $pay ? self::cardFields($pay) : [], ['external_transaction_id' => self::txId('TU', $reference)]), 50, true);
        $toMain = $target !== $d;
        $amount = '$'.number_format($cents / 100, 2);
        if ($line !== null) {
            LineEvent::create(['line_id' => $line->id, 'event' => $r->ok() ? 'topped_up' : 'step_failed',
                'summary' => ($r->ok() ? 'Top-up '.$amount.' through Telgoo5' : 'Top-up '.$amount.' through Telgoo5 not done: '.mb_substr($r->message(), 0, 150)).($pay ? ' (card •'.self::last4($pay).')' : '')
                    .($toMain ? ' (to the family\'s main line '.self::ten((string) $target['mdn']).')' : ''),
                'detail' => ['reference' => $reference, 'enrollment' => $target['enrollment_id'], 'cents' => $cents], 'by' => $by]);
        }
        if (! $r->ok()) {
            return $r->noAnswer()
                ? ['ok' => false, 'unknown' => true, 'code' => 'unknown', 'message' => 'No clear answer from the network. Check the line before sending it again.']
                : ['ok' => false, 'code' => 'refused', 'message' => 'The top-up was refused: '.$r->message()];
        }
        $after = $this->info(['enrollment_id' => strtoupper((string) $d['enrollment_id'])]) ?? $d;
        if ($line !== null) {
            $this->compare($line, $after);
        }

        return ['ok' => true, 'message' => $amount.' added'.($toMain ? ' to the family\'s main line, which pays the family\'s renewals.' : ' to the line\'s balance.'), 'info' => $after, 'to_main' => $toMain];
    }

    /**
     * A top-up (data, international calling) on a line run by Telgoo5 (add_topup). $free: payment skipped (staff; the
     * reason is kept on the line); otherwise the money was taken before (CASH, as the dealer portal sends). Telgoo5's
     * plan_id is read from topup_list for the line's state and network. Only an Active or Suspend line.
     *
     * @return array{ok: bool, code?: string, message: string, info?: array}
     */
    public function addTopup(string $number, \App\Models\Plan $addon, bool $free, string $reference, string $by, ?Line $line = null, ?array $pay = null): array
    {
        $code = trim((string) $addon->t5_plan_code);
        if ($addon->kind !== 'addon' || $code === '') {
            return ['ok' => false, 'code' => 'invalid', 'message' => 'This top-up has no code in the current system.'];
        }
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return ['ok' => false, 'code' => 'not_found', 'message' => 'No line with this number.'];
        }
        if (! in_array(self::status($d), ['active', 'suspended'], true)) {
            return ['ok' => false, 'code' => 'invalid', 'message' => 'A top-up needs an active line (this one is '.str_replace('_', ' ', self::status($d)).').'];
        }
        $net = \App\Models\Plan::NETWORKS[($addon->networks ?? [])[0] ?? ''] ?? null;
        if ($net !== null && self::network((string) ($d['carrier'] ?? '')) !== $net) {
            return ['ok' => false, 'code' => 'invalid', 'message' => 'This top-up is for another network than the line.'];
        }
        $state = strtoupper((string) ($d['service_state'] ?? ''));
        $l = $this->t5->call('/topup', array_filter(['action' => 'topup_list', 'topup_type' => 'ALL', 'payment_method' => 'Credit Card', 'state' => $state,
            'external_transaction_id' => self::txId('TL')]), 40);
        if (! $l->ok()) {
            throw new Unavailable('top-up list: '.$l->message());
        }
        $theirs = collect((array) ($l->get('data') ?? []))->filter(fn ($x) => is_array($x))->flatten(1)->map(fn ($x) => (array) $x)
            ->first(fn ($x) => trim((string) ($x['plan_code'] ?? '')) === $code && self::network((string) ($x['carrier'] ?? '')) === self::network((string) ($d['carrier'] ?? '')));
        if ($theirs === null) {
            return ['ok' => false, 'code' => 'invalid', 'message' => 'This top-up is not offered for this line ('.$state.').'];
        }
        $e = strtoupper((string) $d['enrollment_id']);
        $method = $free ? (string) config('services.telgoo5.free_topup_method', 'OTHER_PAYMENT_OPTION') : 'CASH';
        $r = $this->t5->call('/topup', array_merge(['action' => 'add_topup', 'enrollment_id' => $e, 'plan_id' => (string) ($theirs['plan_id'] ?? ''), 'plan_code' => $code,
            'mdn' => self::ten((string) $d['mdn']), 'payment_method' => $method, 'topup_type' => (string) ($theirs['type'] ?? ''),
            'card_type' => '', 'card_number' => '', 'cvv' => '', 'expiration_month' => '', 'expiration_year' => '', 'name_on_card' => '',
            'billing_state' => '', 'billing_city' => '', 'billing_zip' => '', 'billing_address1' => '', 'billing_address2' => '',
            'multi_topup_enrollment_ids' => []], $pay && ! $free ? self::cardFields($pay) : [], ['external_transaction_id' => self::txId('AT', $reference)]), 50, true);
        if ($line !== null) {
            LineEvent::create(['line_id' => $line->id, 'event' => $r->ok() ? 'topup_added' : 'step_failed',
                'summary' => ($r->ok() ? '' : 'Not done: ').$addon->name.($free ? ' given free (payment skipped)' : ' added').' through Telgoo5'.($pay && ! $free ? ' (card •'.self::last4($pay).')' : '').($r->ok() ? '' : ': '.mb_substr($r->message(), 0, 150)),
                'detail' => ['addon' => $addon->code, 'free' => $free, 'reference' => $reference, 'enrollment' => $e], 'by' => mb_substr($by, 0, 150)]);
        }
        if (! $r->ok()) {
            return $r->noAnswer()
                ? ['ok' => false, 'code' => 'unknown', 'message' => 'No clear answer from the network. Check the line before trying again.']
                : ['ok' => false, 'code' => 'refused', 'message' => 'The top-up was refused: '.$r->message()];
        }

        return ['ok' => true, 'message' => $addon->name.($free ? ' given free.' : ' added.'), 'info' => $this->info(['enrollment_id' => $e]) ?? $d];
    }

    /**
     * Usage for the plan period (get_usage, as the portal's Customer lookup reads it): data in MB, voice minutes, texts.
     * @return array{known: bool, data_mb?: float, minutes?: int, texts?: int, from: string, to: string}
     */
    public function usage(string $enrollment, ?string $from): array
    {
        $to = now()->toDateString();
        $from = $from && $from <= $to ? $from : now()->subDays(30)->toDateString();
        $r = $this->t5->call('/usage', ['action' => 'get_usage', 'enrollment_id' => $enrollment, 'start_date' => $from, 'end_date' => $to,
            'external_transaction_id' => self::txId('US')], 40);
        $t = $r->ok() ? $r->get('data.total_usage') : null;
        if (! is_array($t)) {
            return ['known' => false, 'from' => $from, 'to' => $to];
        }
        $n = fn ($v) => is_numeric($v) ? (float) $v : 0.0;

        return ['known' => true, 'data_mb' => round($n($t['data'] ?? 0), 1), 'minutes' => (int) round($n($t['voice'] ?? 0)),
            'texts' => (int) round($n($t['sms'] ?? 0) + $n($t['mms'] ?? 0)), 'from' => $from, 'to' => $to];
    }

    /** Wi-Fi Calling through Telgoo5 (change_feature WFC): ON is sent OFF then ON, with the line's service address as the 911 address. */
    public function wifiCalling(string $number, bool $on, string $by, ?Line $line = null): array
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return ['ok' => false, 'message' => 'No line with this number.'];
        }
        $send = fn (string $action) => $this->t5->call('/features', ['action' => 'change_feature', 'feature_code' => 'WFC', 'feature_action' => $action,
            'enrollment_id' => strtoupper((string) $d['enrollment_id']), 'address_one' => (string) ($d['service_address_one'] ?? ''),
            'address_two' => (string) ($d['service_address_two'] ?? ''), 'city' => (string) ($d['service_city'] ?? ''), 'state' => (string) ($d['service_state'] ?? ''),
            'zip_code' => substr(preg_replace('/\D/', '', (string) ($d['service_zip'] ?? '')), 0, 5), 'external_transaction_id' => self::txId('WF')], 50, true);
        if ($on) {
            $send('Inactive');
        }
        $r = $send($on ? 'Active' : 'Inactive');
        $ok = $r->ok() || stripos($r->message(), 'already') !== false;
        $this->event($line, $ok ? 'wifi_calling' : 'step_failed', 'Wi-Fi Calling '.($on ? 'on' : 'off').' through Telgoo5'.($ok ? '' : ' not done: '.mb_substr($r->message(), 0, 150)), $by);
        if ($ok && $line) {
            $line->update(['wifi_calling' => $on ? 'on' : 'off']);
        }

        return ['ok' => $ok, 'message' => $ok ? 'Wi-Fi Calling is '.($on ? 'on.' : 'off.') : 'Not done: '.$r->message()];
    }

    /** A new phone number (mdn_change, as the portal sends it); the SIM stays. Only an active or suspended line. */
    public function changeNumber(string $number, string $zip, string $by, ?Line $line = null): array
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return ['ok' => false, 'message' => 'No line with this number.'];
        }
        if (! in_array(self::status($d), ['active', 'suspended'], true)) {
            return ['ok' => false, 'message' => 'Only an active or suspended line can get a new number.'];
        }
        $r = $this->t5->call('/customer', array_filter(['action' => 'mdn_change', 'enrollment_id' => strtoupper((string) $d['enrollment_id']),
            'zip_code' => substr(preg_replace('/\D/', '', $zip), 0, 5), 'external_transaction_id' => self::txId('MC')], fn ($v) => $v !== ''), 90, true);
        $new = self::ten((string) ($r->get('data.MDN') ?? ''));
        if (! $r->ok() || $new === '') {
            $this->event($line, 'step_failed', 'Number change through Telgoo5 not done: '.mb_substr($r->message(), 0, 150), $by);

            return ['ok' => false, 'message' => 'The number could not be changed: '.$r->message()];
        }
        $this->event($line, 'number_changed', 'Number changed through Telgoo5: '.self::ten($number).' → '.$new, $by);
        if ($line && ! Line::where('msisdn', $new)->exists()) {
            $line->update(['msisdn' => $new]);   // Telgoo5 wins
        }

        return ['ok' => true, 'message' => 'The new number is '.$new.'.', 'new' => $new];
    }

    public const SIM_REASONS = ['lost' => ['Lost or stolen', 'LOST_BY_CUSTOMER'], 'damaged' => ['Damaged or not working', 'BAD'], 'courtesy' => ['New phone or other reason', 'COURTESY_CHANGE']];

    /** A new SIM ($newSim) or a new eSIM ($esim) through Telgoo5 (sim_swap, as the portal sends it); the number stays. */
    public function changeSim(string $number, string $newSim, bool $esim, string $reason, string $by, ?Line $line = null): array
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return ['ok' => false, 'message' => 'No line with this number.'];
        }
        $newSim = preg_replace('/\D/', '', $newSim);
        if (! $esim && (strlen($newSim) < 18 || strlen($newSim) > 22)) {
            return ['ok' => false, 'message' => 'Enter the new SIM number (the 19 or 20 digits on the SIM card).'];
        }
        if (! in_array(strtolower((string) ($d['status'] ?? '')), ['active', 'suspend', 'suspended', 'dispatched'], true)) {
            return ['ok' => false, 'message' => 'Only an active or suspended line can get a new '.($esim ? 'eSIM' : 'SIM').'.'];
        }
        $model = (string) config('services.telgoo5.sim_swap_model_id', '') ?: (string) ($d['make_model_id'] ?? '');
        $r = $this->t5->call('/inventory', array_filter(['action' => 'sim_swap', 'enrollment_id' => strtoupper((string) $d['enrollment_id']), 'new_esn' => $esim ? '' : $newSim,
            'model_id' => $model, 'change_type' => 'Electronic', 'change_reason_process' => self::SIM_REASONS[$reason][1] ?? 'COURTESY_CHANGE',
            'store_id' => (string) config('services.telgoo5.agent_id'), 'is_esim_swap' => $esim ? 'Y' : 'N', 'external_transaction_id' => self::txId('SW')],
            fn ($v) => $v !== ''), 90, true);
        if (! $r->ok()) {
            $this->event($line, 'step_failed', ($esim ? 'New eSIM' : 'SIM change').' through Telgoo5 not done: '.mb_substr($r->message(), 0, 150), $by);

            return ['ok' => false, 'message' => ($esim ? 'The new eSIM could not be made: ' : 'The SIM could not be changed: ').$r->message()];
        }
        $got = $esim ? preg_replace('/\D/', '', (string) ($r->get('data.NEW_ESIM') ?? '')) : $newSim;
        $this->event($line, 'sim_changed', ($esim ? 'New eSIM' : 'SIM changed').' through Telgoo5'.($got ? ': …'.substr($got, -4) : ''), $by);
        if ($line && $got) {
            $line->update(['iccid' => $got]);
        }

        return ['ok' => true, 'message' => $esim ? 'A new eSIM was made; the old one stops working. Show its QR code from the lookup.' : 'The SIM was changed; the old one stops working.'];
    }

    public const DEVICE_REASONS = ['upgrade' => ['New phone (upgrade)', 'FREE'], 'damaged' => ['Damaged or not working', 'BAD'], 'lost' => ['Lost or stolen', 'REMOVED']];

    /** A new phone on the line (device_swap: the new IMEI); the number and SIM stay. */
    public function deviceSwap(string $number, string $imei, string $reason, string $by, ?Line $line = null): array
    {
        $imei = preg_replace('/\D/', '', $imei);
        if (strlen($imei) < 14 || strlen($imei) > 16) {
            return ['ok' => false, 'message' => 'Enter the new phone\'s IMEI (15 digits: dial *#06#).'];
        }
        $d = $this->inService($number);
        if (is_string($d)) {
            return ['ok' => false, 'message' => $d];
        }
        $r = $this->t5->call('/inventory', ['action' => 'device_swap', 'enrollment_id' => strtoupper((string) $d['enrollment_id']), 'new_device_id' => $imei,
            'change_device_reason_status' => self::DEVICE_REASONS[$reason][1] ?? 'FREE', 'model_id' => '', 'external_transaction_id' => self::txId('DS')], 90, true);
        if (! $r->ok()) {
            $this->event($line, 'step_failed', 'Device swap through Telgoo5 not done: '.mb_substr($r->message(), 0, 150), $by);

            return ['ok' => false, 'message' => 'The phone could not be changed: '.$r->message()];
        }
        $this->event($line, 'device_changed', 'Device swap through Telgoo5: IMEI …'.substr($imei, -4), $by);
        $line?->update(['imei' => $imei]);

        return ['ok' => true, 'message' => 'The new phone is on the line.'];
    }

    /**
     * Renew the plan, or change it, paid from the customer's Telgoo5 wallet (change_plan, WALLET, IMMEDIATE, as the dealer
     * portal's renewal). The wallet must hold the price: top up first. A family member's plan is renewed from the main line.
     */
    public function changePlan(string $number, \App\Models\Plan $plan, bool $renew, string $by, ?Line $line = null): array
    {
        $d = $this->inService($number);
        if (is_string($d)) {
            return ['ok' => false, 'message' => $d];
        }
        $parent = self::ten((string) ($d['parent_info']['telephone_number'] ?? ''));
        if ($parent !== '' && $parent !== self::ten((string) $d['mdn'])) {
            return ['ok' => false, 'message' => 'This line is part of a family: renew or change the plan from the main line ('.$parent.').'];
        }
        $zip = substr(preg_replace('/\D/', '', (string) ($d['service_zip'] ?? $d['zip_code'] ?? '')), 0, 5);
        $state = strtoupper(substr((string) ($d['service_state'] ?? $d['state'] ?? ''), 0, 2));
        $carrier = $line?->carrier ?? \App\Models\Carrier::where('code', 'pwg')->first();
        $planId = $carrier ? app(Activation::class)->planId($plan, $zip, $state, $carrier) : null;
        if (! $planId) {
            return ['ok' => false, 'message' => 'Telgoo5 has no plan with code '.($plan->t5_plan_code ?: '(none)').' for '.$state.' '.$zip.'. Check the plan\'s Telgoo5 code (Plans).'];
        }
        $wallet = is_numeric($d['wallet_balance'] ?? null) ? (int) round((float) $d['wallet_balance'] * 100) : 0;
        $price = (int) (app(\App\Plans\PlanPricing::class)->current($plan, $state)['price'] ?? 0);
        if ($price > 0 && $wallet < $price) {
            return ['ok' => false, 'message' => 'The wallet has $'.number_format($wallet / 100, 2).'; '.$plan->name.' costs $'.number_format($price / 100, 2).'. Top up the difference first, then renew.'];
        }
        $e = strtoupper((string) $d['enrollment_id']);
        $type = $renew ? 'RENEW_PLAN' : 'CHANGE_PLAN';
        $members = array_values(array_filter(array_map('strtoupper', array_keys((array) ($d['child_info'] ?? [])))));
        $r = $this->t5->call('/plan', ['action' => 'change_plan', 'enrollment_id' => $e, 'enrollment_ids' => array_values(array_unique(array_merge([$e], $members))),
            'plan_id' => $planId, 'no_of_months' => 1, 'payment_type' => $type, 'change_plan_type' => $type, 'change_type' => 'IMMEDIATE',
            'keep_original_expiry' => 'N', 'coupon_info' => null, 'payment_method' => 'WALLET',
            'billing_state' => (string) ($d['billing_state'] ?? $state), 'billing_city' => (string) ($d['billing_city'] ?? ($d['service_city'] ?? '')),
            'billing_zip' => (string) ($d['billing_zip_code'] ?? $zip), 'billing_address1' => (string) ($d['service_address_one'] ?? ''), 'billing_address2' => '',
            'email' => (string) ($d['email_id'] ?? ''), 'external_transaction_id' => self::txId('CP')], 90, true);
        if (! $r->ok()) {
            $this->event($line, 'step_failed', ($renew ? 'Renewal' : 'Plan change').' through Telgoo5 not done: '.mb_substr($r->message(), 0, 150), $by);

            return ['ok' => false, 'message' => ($renew ? 'The plan could not be renewed: ' : 'The plan could not be changed: ').$r->message()];
        }
        $this->event($line, $renew ? 'renewed' : 'plan_change', ($renew ? 'Renewed' : 'Plan changed to').' '.$plan->name.' through Telgoo5 (from the wallet)', $by);

        return ['ok' => true, 'message' => ($renew ? 'Renewed: ' : 'Plan changed to ').$plan->name.', paid from the wallet. It can take a minute or two to show on the account'
            .(strtolower((string) ($d['status'] ?? '')) === 'suspend' ? '; the line stays suspended until Telgoo5 restores it.' : '.')];
    }

    /** Voicemail reset (vm_reset) or network reset (network_reset) on the line. */
    public function feature(string $number, string $what, string $by, ?Line $line = null): array
    {
        $d = $this->inService($number);
        if (is_string($d)) {
            return ['ok' => false, 'message' => $d];
        }
        $vm = $what === 'vm_reset';
        $r = $this->t5->call('/features', ['action' => $vm ? 'vm_reset' : 'network_reset', 'enrollment_id' => strtoupper((string) $d['enrollment_id'])]
            + ($vm ? ['old_voice_mail_pwd' => '', 'enable' => 'Y'] : []) + ['external_transaction_id' => self::txId($vm ? 'VM' : 'NR')], 60, true);
        $label = $vm ? 'Voicemail reset' : 'Network reset';
        $this->event($line, $r->ok() ? ($vm ? 'voicemail_reset' : 'network_reset') : 'step_failed', $label.' through Telgoo5'.($r->ok() ? '' : ' not done: '.mb_substr($r->message(), 0, 150)), $by);

        return $r->ok() ? ['ok' => true, 'message' => $vm ? 'Voicemail reset: the customer sets a new voicemail password when they next call voicemail.' : 'Network reset sent: the customer restarts the phone.']
            : ['ok' => false, 'message' => $label.' not done: '.$r->message()];
    }

    /** Cancel the line at the carrier (change_account_status Inactive, Electronically, with the disconnection reason set in Integrations). */
    public function cancelLine(string $number, string $by, ?Line $line = null): array
    {
        $issue = (int) config('services.telgoo5.cancel_issue_id');
        if ($issue < 1) {
            return ['ok' => false, 'message' => 'Set the disconnection reason ID first (Settings > Integrations > Telgoo5; Telgoo5 PC448).'];
        }
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return ['ok' => false, 'message' => 'No line with this number.'];
        }
        $r = $this->t5->call('/customer', ['action' => 'change_account_status', 'enrollment_id' => strtoupper((string) $d['enrollment_id']), 'status' => 'Inactive',
            'account_change_type' => 'Electronically', 'issue_id' => $issue, 'send_to_nlad' => 'N', 'external_transaction_id' => self::txId('CX')], 90, true);
        if (! $r->ok()) {
            $this->event($line, 'step_failed', 'Cancel through Telgoo5 not done: '.mb_substr($r->message(), 0, 150), $by);

            return ['ok' => false, 'message' => 'The line could not be cancelled: '.$r->message()];
        }
        $this->event($line, 'cancelled', 'Line cancelled at the carrier through Telgoo5', $by);
        if ($line) {
            $line->forceFill(['status' => 'deactivated', 'msisdn' => null, 't5_data' => ['former_mdn' => (string) $line->msisdn] + (array) $line->t5_data])->save();
        }

        return ['ok' => true, 'message' => 'The line is cancelled at the carrier. Its number is kept on the line as its former number.'];
    }

    /**
     * Bring a number from another carrier onto a line already in service (an existing subscriber's port-in):
     * validate_portin first (the number can move), then create_portin_v2_when_create_customer_was_called_without_portin_tag
     * on the line's enrollment. The line keeps working on its current number until the port completes; then Telgoo5
     * puts the ported number on it. $in: number, current_carrier, account, pin, first_name, last_name, address1,
     * address2, city, state, zip (as on the old carrier's account).
     */
    public function portInExisting(string $lineNumber, array $in, string $by, ?Line $line = null): array
    {
        $d = $this->inService($lineNumber);
        if (is_string($d)) {
            return ['ok' => false, 'message' => $d];
        }
        $port = self::ten((string) ($in['number'] ?? ''));
        if ($port === '' || $port === self::ten((string) $d['mdn'])) {
            return ['ok' => false, 'message' => 'Enter the 10-digit number to bring in (not the line\'s current number).'];
        }
        $carrier = strtoupper((string) ($d['carrier'] ?? ''));
        $v = $this->t5->call('/inventory', ['action' => 'validate_portin', 'mdn' => $port, 'carrier' => $carrier, 'zip_code' => (string) ($in['zip'] ?? ''),
            'external_transaction_id' => self::txId('VP')], 60);
        if (! $v->ok() && ! $v->noAnswer()) {
            return ['ok' => false, 'message' => 'The number cannot move to this line: '.$v->message()];
        }
        $e = strtoupper((string) $d['enrollment_id']);
        $r = $this->t5->call('/port', ['action' => 'create_portin_v2_when_create_customer_was_called_without_portin_tag', 'enrollment_id' => $e,
            'first_name' => (string) $in['first_name'], 'last_name' => (string) $in['last_name'], 'account_number' => (string) $in['account'],
            'password_pin' => (string) $in['pin'], 'zip_code' => (string) $in['zip'], 'state' => strtoupper((string) $in['state']), 'city' => (string) $in['city'],
            'address_one' => (string) $in['address1'], 'address_two' => (string) ($in['address2'] ?? ''), 'port_number' => $port,
            'imei' => str_contains($carrier, 'ATT') ? (string) (preg_replace('/\D/', '', (string) ($d['esn_number'] ?? '')) ?: '') : '',
            'sim' => self::iccid($d) ?? '', 'current_carrier' => (string) ($in['current_carrier'] ?? ''), 'external_transaction_id' => self::txId('PI')], 90, true);
        if (! $r->ok()) {
            $this->event($line, 'step_failed', 'Port-in of '.$port.' through Telgoo5 not sent: '.mb_substr($r->message(), 0, 150), $by);

            return ['ok' => false, 'message' => ($r->noAnswer() ? 'No clear answer from Telgoo5 (check the port status before sending again): ' : 'The port-in was not accepted: ').$r->message()];
        }
        $this->event($line, 'port_requested', 'Port-in of '.$port.' onto this line asked through Telgoo5 (from '.($in['current_carrier'] ?? 'another carrier').')', $by);

        return ['ok' => true, 'number' => $port, 'message' => 'Port-in of '.$port.' sent. The line keeps its current number until the port completes (usually minutes to a few hours); check its status on the line.'];
    }

    /** query_portin for a number being brought onto a line (the port number, not the line's current one). */
    public function portStatusOnto(string $lineNumber, string $portNumber): ?string
    {
        $d = $this->info(['mdn' => self::ten($lineNumber)]);
        if ($d === null) {
            return null;
        }
        $r = $this->t5->call('/port', array_merge($this->portBase($d, 'query_portin'), ['mdn' => self::ten($portNumber), 'port_number' => self::ten($portNumber)]), 50);
        $text = trim((string) ($r->get('data.DESCRIPTION') ?? $r->get('errors.DESCRIPTION') ?? ''));
        if (str_contains(strtolower($text), 'no port-in request found')) {
            return null;
        }

        return $text !== '' ? preg_replace('/^QueryPortin:\s*(Portin Status\s*-\s*)?/i', '', $text) : ($r->ok() ? 'Success' : $r->message());
    }

    /** customer_info for a line that is in service (Active, Suspend, Dispatched), or why not. @return array|string */
    private function inService(string $number): array|string
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return 'No line with this number.';
        }

        return in_array(strtolower((string) ($d['status'] ?? '')), ['active', 'suspend', 'suspended', 'dispatched'], true) ? $d : 'Only a line in service can be changed (Telgoo5 says '.($d['status'] ?? '?').').';
    }

    private function event(?Line $line, string $event, string $summary, string $by): void
    {
        if ($line) {
            LineEvent::create(['line_id' => $line->id, 'event' => $event, 'summary' => mb_substr($summary, 0, 255), 'by' => mb_substr($by, 0, 150)]);
        }
    }

    /** The eSIM's activation code (customer_info e_sim_details), logged like every eSIM QR look. */
    public function esim(string $number, string $by, string $reason): ?array
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return null;
        }
        $e = strtoupper((string) $d['enrollment_id']);
        $esim = (array) (($d['e_sim_details'] ?? [])[$e] ?? []);
        $code = trim((string) ($esim['qr_code'] ?? ''));
        if ($code === '' || (string) ($esim['is_esim'] ?? '1') === '0') {
            return ['number' => self::ten((string) $d['mdn']), 'code' => ''];
        }
        SensitiveAccess::create(['subject_type' => 'line', 'subject_ref' => '…'.substr(self::ten((string) $d['mdn']), -4), 'what' => 'esim_qr',
            'by' => mb_substr($by, 0, 100), 'reason' => mb_substr($reason, 0, 255), 'source' => 'telgoo5']);
        $parts = explode('$', $code);

        return ['number' => self::ten((string) $d['mdn']), 'iccid' => self::iccid($d), 'code' => $code, 'smdp' => $parts[1] ?? null, 'matching_id' => $parts[2] ?? null,
            'svg' => (new Writer(new ImageRenderer(new RendererStyle(260, 2), new SvgImageBackEnd)))->writeString($code)];
    }

    /**
     * A port-in's details corrected (update_portin, as the portal sends it). Only fields given are sent.
     *
     * @param  array{account?: string, pin?: string, first_name?: string, last_name?: string, address1?: string, address2?: string, city?: string, state?: string, zip?: string}  $in
     * @return array{ok: bool, code?: string, message: string}
     */
    public function portFix(string $number, array $in): array
    {
        return $this->port($number, 'update_portin', array_filter([
            'port_account_number' => $in['account'] ?? '', 'port_account_password' => $in['pin'] ?? '',
            'port_first_name' => $in['first_name'] ?? '', 'port_last_name' => $in['last_name'] ?? '',
            'port_address_one' => $in['address1'] ?? '', 'port_address_two' => $in['address2'] ?? '', 'port_city' => $in['city'] ?? '',
            'port_state' => strtoupper((string) ($in['state'] ?? '')), 'port_zip_code' => $in['zip'] ?? '',
        ], fn ($v) => trim((string) $v) !== ''), 'Port-in details sent again.');
    }

    public function portCancel(string $number): array
    {
        return $this->port($number, 'cancel_port', [], 'Port-in cancelled. The number stays with the old carrier.');
    }

    /** query_portin: the port's status in words, or null when there is no port. */
    public function portStatus(string $number): ?string
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return null;
        }
        $r = $this->t5->call('/port', $this->portBase($d, 'query_portin'), 50);
        $text = trim((string) ($r->get('data.DESCRIPTION') ?? $r->get('errors.DESCRIPTION') ?? ''));
        if (str_contains(strtolower($text), 'no port-in request found')) {
            return null;
        }

        return $text !== '' ? preg_replace('/^QueryPortin:\s*(Portin Status\s*-\s*)?/i', '', $text) : ($r->ok() ? 'Success' : $r->message());
    }

    /** Cancel a port-in onto a line (the port number, not the line's current one). */
    public function portCancelOnto(string $lineNumber, string $portNumber): array
    {
        return $this->port($lineNumber, 'cancel_port', ['mdn' => self::ten($portNumber), 'port_number' => self::ten($portNumber)], 'Port-in cancelled. The number stays with the old carrier.');
    }

    private function port(string $number, string $action, array $fields, string $done): array
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return ['ok' => false, 'code' => 'not_found', 'message' => 'No port-in for this number.'];
        }
        $r = $this->t5->call('/port', array_merge($this->portBase($d, $action), $fields), 50, true);
        if (! $r->ok()) {
            return ['ok' => false, 'code' => $r->noAnswer() ? 'unknown' : 'refused', 'message' => ($r->noAnswer() ? 'No clear answer: ' : 'Not accepted: ').$r->message()];
        }

        return ['ok' => true, 'message' => $done];
    }

    private function portBase(array $d, string $action): array
    {
        $e = strtoupper((string) $d['enrollment_id']);

        return ['action' => $action, 'request_name' => 'port', 'enroll_id' => $e, 'enrollment_id' => $e, 'esn' => self::iccid($d) ?? '',
            'mdn' => self::ten((string) $d['mdn']), 'port_number' => self::ten((string) $d['mdn']), 'carrier' => strtoupper((string) ($d['carrier'] ?? '')),
            'external_transaction_id' => self::txId('PT')];
    }

    /** The fields compared with a BSS line. */
    private function fields(array $d): array
    {
        $imei = preg_replace('/\D/', '', (string) ($d['esn_number'] ?? ''));

        return ['status' => self::status($d), 'paid_through' => self::date($d['plan_expiry_date'] ?? null), 'iccid' => self::iccid($d),
            'imei' => strlen($imei) >= 14 && strlen($imei) <= 16 ? $imei : null];   // the device field is not always an IMEI
    }

    public static function iccid(array $d): ?string
    {
        $e = strtoupper((string) ($d['enrollment_id'] ?? ''));
        $esim = (array) (($d['e_sim_details'] ?? [])[$e] ?? []);
        $v = preg_replace('/\D/', '', (string) ($esim['ICCID'] ?? ($d['sim'] ?? ($d['iccid'] ?? ''))));

        return $v !== '' ? $v : null;
    }

    public static function network(string $code): ?string
    {
        $c = strtoupper(trim($code));

        return match (true) {
            $c === '' => null,
            str_starts_with($c, 'TM') => 'T-Mobile',
            str_contains($c, 'ATT') || str_contains($c, 'AT&T') => 'AT&T',
            str_starts_with($c, 'VZ') || str_contains($c, 'VERIZON') => 'Verizon',
            default => 'Other',
        };
    }

    /** Telgoo5's transaction ID: letters and digits only. With a $key (a caller's reference) the same key gives the same ID. */
    public static function txId(string $kind, ?string $key = null): string
    {
        return 'BSS'.$kind.strtoupper(substr(hash('sha256', $key ?? (microtime().random_bytes(8))), 0, 14));
    }

    public static function ten(string $m): string
    {
        $m = preg_replace('/\D/', '', $m);
        if (strlen($m) === 11 && $m[0] === '1') {
            $m = substr($m, 1);
        }

        return strlen($m) === 10 ? $m : '';
    }

    private static function date(mixed $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '' || str_starts_with($v, '0000')) {
            return null;
        }
        try {
            $d = \Illuminate\Support\Carbon::parse($v);
        } catch (\Throwable) {
            return null;
        }

        return $d->toDateString();
    }
}
