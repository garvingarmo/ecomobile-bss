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
    public function info(array $by): ?array
    {
        $r = $this->t5->call('/customer', array_merge(['action' => 'customer_info', 'order_by_type' => 'DESC', 'enrollment_id' => '', 'mdn' => '',
            'sim' => '', 'email' => '', 'zip_code' => '', 'dob' => '', 'ssn_last_four' => '', 'get_child_detail' => 'Y', 'get_parent_detail' => 'Y',
            'external_transaction_id' => self::txId('CI')], $by), 40);
        if (! $r->ok() && $r->noAnswer()) {
            throw new Unavailable($r->message());
        }
        $row = $r->ok() ? (array) ($r->get('data.0') ?? []) : [];

        return $row && ! empty($row['enrollment_id']) ? json_decode(json_encode($row), true) : null;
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
            'renews' => self::date($b['NEXT_RENEWAL'] ?? null), 'data_kb' => is_numeric($b['DATA'] ?? null) ? (float) $b['DATA'] : null];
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

        return ['number' => $mdn, 'status' => self::status($d), 'network' => self::network((string) ($d['carrier'] ?? '')),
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

        return match (true) {
            $disc => 'deactivated',
            $s === 'active' => 'active',
            in_array($s, ['suspend', 'suspended'], true) => 'suspended',
            $s === 'dispatched' => 'pending_payment',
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
    public function topUp(string $number, int $cents, string $reference, string $by, ?Line $line = null): array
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
        $r = $this->t5->call('/wallet', ['action' => 'add_wallet', 'enrollment_id' => strtoupper((string) $target['enrollment_id']),
            'amount' => number_format($cents / 100, 2, '.', ''), 'payment_method' => 'CASH', 'card_type' => '', 'card_number' => '', 'cvv' => '',
            'expiration_month' => '', 'expiration_year' => '', 'name_on_card' => '', 'billing_state' => '', 'billing_city' => '', 'billing_zip' => '',
            'billing_address1' => '', 'billing_address2' => '', 'external_transaction_id' => self::txId('TU', $reference)], 50, true);
        $toMain = $target !== $d;
        $amount = '$'.number_format($cents / 100, 2);
        if ($line !== null) {
            LineEvent::create(['line_id' => $line->id, 'event' => $r->ok() ? 'topped_up' : 'step_failed',
                'summary' => ($r->ok() ? 'Top-up '.$amount.' through Telgoo5' : 'Top-up '.$amount.' through Telgoo5 not done: '.mb_substr($r->message(), 0, 150))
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
    public function addTopup(string $number, \App\Models\Plan $addon, bool $free, string $reference, string $by, ?Line $line = null): array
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
        $r = $this->t5->call('/topup', ['action' => 'add_topup', 'enrollment_id' => $e, 'plan_id' => (string) ($theirs['plan_id'] ?? ''), 'plan_code' => $code,
            'mdn' => self::ten((string) $d['mdn']), 'payment_method' => $method, 'topup_type' => (string) ($theirs['type'] ?? ''),
            'card_type' => '', 'card_number' => '', 'cvv' => '', 'expiration_month' => '', 'expiration_year' => '', 'name_on_card' => '',
            'billing_state' => '', 'billing_city' => '', 'billing_zip' => '', 'billing_address1' => '', 'billing_address2' => '',
            'multi_topup_enrollment_ids' => [], 'external_transaction_id' => self::txId('AT', $reference)], 50, true);
        if ($line !== null) {
            LineEvent::create(['line_id' => $line->id, 'event' => $r->ok() ? 'topup_added' : 'step_failed',
                'summary' => ($r->ok() ? '' : 'Not done: ').$addon->name.($free ? ' given free (payment skipped)' : ' added').' through Telgoo5'.($r->ok() ? '' : ': '.mb_substr($r->message(), 0, 150)),
                'detail' => ['addon' => $addon->code, 'free' => $free, 'reference' => $reference, 'enrollment' => $e], 'by' => mb_substr($by, 0, 150)]);
        }
        if (! $r->ok()) {
            return $r->noAnswer()
                ? ['ok' => false, 'code' => 'unknown', 'message' => 'No clear answer from the network. Check the line before trying again.']
                : ['ok' => false, 'code' => 'refused', 'message' => 'The top-up was refused: '.$r->message()];
        }

        return ['ok' => true, 'message' => $addon->name.($free ? ' given free.' : ' added.'), 'info' => $this->info(['enrollment_id' => $e]) ?? $d];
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

    private function port(string $number, string $action, array $fields, string $done): array
    {
        $d = $this->info(['mdn' => self::ten($number)]);
        if ($d === null) {
            return ['ok' => false, 'code' => 'not_found', 'message' => 'No port-in for this number.'];
        }
        $r = $this->t5->call('/port', $this->portBase($d, $action) + $fields, 50, true);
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
        return ['status' => self::status($d), 'paid_through' => self::date($d['plan_expiry_date'] ?? null), 'iccid' => self::iccid($d),
            'imei' => preg_replace('/\D/', '', (string) ($d['esn_number'] ?? '')) ?: null];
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
