<?php

namespace App\Telgoo5;

use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Line;
use App\Models\LineEvent;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Plan;
use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * New activations through Telgoo5 (owner, Dec 8 2026: "new activations go through Telgoo5 first"), copied from the dealer
 * portal's activation (portal App\Services\Activation\OrderService and LineWatch) with its rules and quirks:
 *
 *  1. every line checked in Telgoo5 before anything is created (SIM in Telgoo5's inventory, for this network and Free;
 *     the IMEI, which must confirm eSIM for an eSIM line; the port; the plan offered in the state);
 *  2. check_service_availability gives the account's (parent) enrollment; every other line its own; line 1 of a new
 *     account is the parent; Add a Line uses the account's enrollment as parent;
 *  3. ONE create_prepaid_postpaid_customer_v2 with every line (parent_enrollment_id inside each line too); each line's
 *     answer matched by its enrollment; no answer at all: the lines are "checking" (SIM held) and the order watch finishes
 *     them if Telgoo5 created them;
 *  4. the first top-up goes to the LINE ITSELF (add_wallet CASH, the plan's price), only once the account reads
 *     Dispatched or Active (read at once, then every 2 seconds for about 8 seconds; otherwise the watch sends it), never
 *     twice; the BSS never pushes an account to Active: Telgoo5 starts the line once the top-up is in;
 *  5. Wi-Fi Calling ON is sent OFF then ON (with the 911 address); not wanted: OFF;
 *  6. the number: Telgoo5 gives it once the line starts; a line without it waits and the watch completes it;
 *  7. a port: query_portin; complete and Dispatched: the top-up; otherwise the watch follows it every 15 minutes.
 *
 * The customer and lines are kept in the BSS marked "run by Telgoo5". Every call goes through the one-at-a-time client.
 */
class Activation
{
    /** Seconds between two status reads (tests set 0). The portal's 2 seconds; never a fixed wait before a call. */
    public static int $pause = 2;

    public function __construct(private Client $t5, private Bridge $bridge)
    {
    }

    public function on(): bool
    {
        return $this->t5->enabled() && (bool) config('services.telgoo5.activations');
    }

    /** Is this carrier's new line created through Telgoo5? */
    public function routes(Carrier $c): bool
    {
        return $this->on() && $c->handled_by === 'telgoo5' && self::code($c) !== null;
    }

    /**
     * Is this line created through Telgoo5? The plan decides (owner, Dec 10 2026: "Activate through" on the plan),
     * when Telgoo5 activations are on and the carrier has a Telgoo5 code.
     */
    public function routesPlan(Carrier $c, \App\Models\Plan $p): bool
    {
        return $p->activatesVia() === 'telgoo5' && $this->on() && self::code($c) !== null;
    }

    public static function code(Carrier $c): ?string
    {
        return config("services.telgoo5.carriers.{$c->code}.code");
    }

    // ------------------------------------------------------------------ plans

    /** Telgoo5's plan_id for a BSS plan in a state (plan_list for the ZIP, kept 6 hours per state). Null: not offered. */
    public function planId(Plan $plan, string $zip, string $state, Carrier $c): ?string
    {
        $code = trim((string) $plan->t5_plan_code);
        if ($code === '') {
            return null;
        }
        $state = strtoupper($state);
        $key = 'telgoo5:plan-list:'.$state;
        $rows = Cache::get($key);
        if (! is_array($rows)) {
            $r = $this->t5->call('/plan', ['action' => 'plan_list', 'zip_code' => $zip, 'enrollment_type' => 'NON_LIFELINE', 'is_family_plan' => 'N',
                'plan_id' => '', 'external_transaction_id' => Bridge::txId('PL')], 40);
            if (! $r->ok()) {
                throw new Unavailable('plan list: '.$r->message());
            }
            $rows = array_values(array_map(fn ($p) => ['plan_id' => (string) (((array) $p)['plan_id'] ?? ''), 'plan_code' => trim((string) (((array) $p)['plan_code'] ?? '')),
                'state' => strtoupper((string) (((array) $p)['plan_state'] ?? '')), 'carriers' => array_map('strtoupper', (array) (((array) $p)['carrier'] ?? []))],
                (array) ($r->get('data') ?? [])));
            Cache::put($key, $rows, now()->addHours(6));
        }
        $match = array_values(array_filter($rows, fn ($p) => $p['plan_id'] !== '' && $p['plan_code'] === $code && in_array($p['state'], ['', $state], true)));
        $mine = array_values(array_filter($match, fn ($p) => in_array(self::code($c), $p['carriers'], true)
            || array_filter($p['carriers'], fn ($x) => Bridge::network($x) === Bridge::network((string) self::code($c)))));

        return ($mine[0] ?? $match[0] ?? null)['plan_id'] ?? null;
    }

    // ------------------------------------------------------------------ checks (nothing created)

    /**
     * Every line checked in Telgoo5 before anything is created. $lines as OrderService::readLines. Returns problems keyed
     * like the order form ("lines.0.iccid" => message); empty = all good.
     */
    public function check(array $lines, string $zip, string $state, ?array $customer): array
    {
        $problems = [];
        if ($customer !== null && trim((string) ($customer['email'] ?? '')) === '') {
            $problems['email'] = 'An email address is needed for this network.';
        }
        foreach ($lines as $i => $l) {
            $c = $l['carrier'];
            $code = (string) self::code($c);
            if ($this->planId($l['plan'], $zip, $state, $c) === null) {
                $problems["lines.{$i}.plan"] = "This plan is not offered in {$state}.";

                continue;
            }
            if (! $l['esim']) {
                $r = $this->t5->call('/inventory', ['esn_number' => (string) $l['iccid'], 'action' => 'get_inventory_sim_detail', 'external_transaction_id' => Bridge::txId('SC')], 30);
                if ($r->noAnswer()) {
                    throw new Unavailable($r->message());
                }
                $d = (array) $r->get('data', []);
                $status = trim((string) ($d['sim_status'] ?? ''));
                $p = match (true) {
                    ! $r->ok() => 'This SIM is not an EcoMobile SIM.',
                    Bridge::network((string) ($d['carrier'] ?? '')) !== Bridge::network($code) => 'This SIM is for another network.',
                    strcasecmp($status, 'Used') === 0 => 'This SIM is already used.',
                    strcasecmp($status, 'Free') !== 0 => 'This SIM cannot be used (status '.($status ?: 'unknown').'). Please contact EcoMobile.',
                    default => null,
                };
                if ($p !== null) {
                    $problems["lines.{$i}.iccid"] = $p;

                    continue;
                }
            }
            if ($l['imei'] || $l['esim']) {
                $dev = $this->device($code, (string) $l['imei']);
                if ($dev['blacklisted']) {
                    $problems["lines.{$i}.imei"] = 'This phone is blacklisted.';

                    continue;
                }
                if ($l['esim'] && $dev['esim'] !== true) {
                    $problems["lines.{$i}.imei"] = $dev['esim'] === false ? 'This phone does not support eSIM.'
                        : 'The network did not confirm that this phone takes an eSIM, so it can only be activated with a physical SIM.';

                    continue;
                }
            }
            if ($l['port']) {
                $payload = ['action' => 'validate_portin', 'mdn' => (string) $l['port']['msisdn'], 'carrier' => $code, 'external_transaction_id' => Bridge::txId('VP')];
                if (preg_match('/^\d{5}$/', (string) ($l['port']['zip'] ?? $zip))) {
                    $payload['zip_code'] = (string) ($l['port']['zip'] ?? $zip);
                }
                $r = $this->t5->call('/inventory', $payload, 50);
                if ($r->noAnswer()) {
                    throw new Unavailable($r->message());
                }
                if (! $r->ok()) {
                    $problems["lines.{$i}.port.number"] = 'This number cannot be ported now: '.$r->message();
                }
            }
        }

        return $problems;
    }

    /** IMEI check (T-Mobile: get_query_device; others: check_device_compatibility). esim: true / false / null (not said). */
    public function device(string $code, string $imei): array
    {
        $r = $this->t5->call('/inventory', ['action' => str_starts_with($code, 'TM') ? 'get_query_device' : 'check_device_compatibility',
            'carrier' => $code, 'imei' => $imei, 'external_transaction_id' => Bridge::txId('DC')], 30);
        $out = ['checked' => $r->ok(), 'esim' => null, 'blacklisted' => false];
        if (! $r->ok()) {
            return $out;
        }
        $flat = [];
        $data = is_array($r->data['data'] ?? null) ? $r->data['data'] : [];
        array_walk_recursive($data, function ($v, $k) use (&$flat) {
            $flat[strtoupper((string) $k)] ??= strtoupper(trim((string) $v));
        });
        $yes = fn (array $keys) => collect($keys)->map(fn ($k) => $flat[$k] ?? null)->first(fn ($v) => $v !== null && $v !== '');
        $e = $yes(['ESIM', 'ESIM_COMPATIBLE', 'ESIMCOMPATIBLE', 'IS_ESIM']);
        $out['esim'] = in_array($e, ['Y', 'YES', 'TRUE'], true) ? true : (in_array($e, ['N', 'NO', 'FALSE'], true) ? false : null);
        $out['blacklisted'] = in_array($yes(['IS_BLACKLISTED', 'BLACKLISTEDINDICATOR', 'BLACKLISTED']), ['Y', 'YES', 'TRUE'], true);

        return $out;
    }

    // ------------------------------------------------------------------ create

    /**
     * The carrier part of an order through Telgoo5 (called by OrderService::activateAll, inside the activation gate).
     * $lines as readLines; $customerData for a new account, $addTo for Add a Line (an account run by Telgoo5).
     */
    public function activate(Order $order, array $lines, ?array $customerData, ?Customer $addTo, string $zip, bool $paid, string $by): Order
    {
        $state = strtoupper((string) (\App\Models\ServiceZip::where('zip', $zip)->value('state') ?? $customerData['state'] ?? $addTo?->state ?? ''));
        $customer = $addTo ?? Customer::create(array_merge((array) $customerData, ['pin' => $customerData['pin'] ?? \App\Customers\CustomerForm::generatePin(),
            'status' => 'pending', 'created_by' => mb_substr($by, 0, 150), 'dealer_ref' => $order->dealer_ref, 'managed_by' => 'telgoo5']));
        $order->update(['customer_id' => $customer->id]);
        $c = ['first_name' => (string) $customer->first_name, 'last_name' => (string) $customer->last_name, 'email' => (string) $customer->email,
            'phone' => (string) $customer->phone, 'address1' => (string) $customer->address1, 'address2' => (string) $customer->address2,
            'city' => (string) $customer->city, 'state' => (string) ($customer->state ?: $state), 'zip' => (string) ($customer->zip ?: $zip)];
        $ols = $order->lines()->orderBy('line_no')->get()->values();

        try {
            $planIds = array_map(fn ($l) => $this->planId($l['plan'], $zip, $state, $l['carrier']), $lines);
            // the account's enrollment: Add a Line: the account's; else a new one; then one per other line
            $parent = $addTo ? (string) $addTo->t5_enrollment_id : $this->enrollment($zip);
            if ($parent === '') {
                return $this->abort($order, $customer, $addTo, 'Service is not available for ZIP '.$zip.'.');
            }
            $enrolls = [];
            foreach ($ols as $i => $ol) {
                $enrolls[$i] = ($i === 0 && ! $addTo) ? $parent : $this->enrollment($zip);
                if ($enrolls[$i] === '') {
                    return $this->abort($order, $customer, $addTo, 'No enrollment for line '.($i + 1).' (ZIP '.$zip.').');
                }
            }
        } catch (Unavailable $e) {
            return $this->abort($order, $customer, $addTo, 'The network did not answer ('.$e->getMessage().'). Nothing was activated or charged; please try again.');
        }

        $payload = ['lines' => [], 'parent_enrollment_id' => $parent, 'action' => 'create_prepaid_postpaid_customer_v2', 'sub_source' => 'plans',
            'request_name' => 'customer', 'sponsor_id' => 'BSS'.$order->id, 'external_transaction_id' => Bridge::txId('CR', 'order:'.$order->id)];
        foreach ($ols as $i => $ol) {
            $payload['lines'][] = $this->linePayload($lines[$i], $ol, $c, $enrolls[$i], (string) $planIds[$i]) + ['parent_enrollment_id' => $parent];
        }
        $created = $this->t5->call('/customer', $payload, 90 + 15 * count($ols), true);
        $results = (array) $created->get('data', []);
        $customer->update(['t5_enrollment_id' => $customer->t5_enrollment_id ?: $parent,
            't5_customer_id' => $customer->t5_customer_id ?: ((string) ($created->get('data.0.data.customer_id') ?? '') ?: null)]);

        if (! $created->ok() && ! $results && $created->noAnswer()) {
            // no answer: the lines may have been created all the same; checked, never just failed (portal 3.19.6)
            Log::warning('Telgoo5 activation: no answer to create', ['order' => $order->id, 'why' => $created->message()]);
            foreach ($ols as $i => $ol) {
                $line = $this->newLine($customer, $ol, $lines[$i], $zip, $enrolls[$i], 'activating', $by, $order);
                if ($ol->is_port) {
                    $ol->update(['status' => 'failed', 'lock_key' => null, 'line_id' => $line->id, 't5_enrollment_id' => $enrolls[$i],
                        'message' => 'No answer from the network for this port (enrollment '.$enrolls[$i].'). Contact EcoMobile before trying again.']);
                    $line->update(['attention' => 'Port line: no answer to the create call; check the port in Telgoo5 (enrollment '.$enrolls[$i].').']);

                    continue;
                }
                $ol->update(['status' => 'checking', 'line_id' => $line->id, 't5_enrollment_id' => $enrolls[$i], 'next_check_at' => now()->addMinute(),
                    'message' => 'The network is slow: the line is checked and finished by itself if it was created. The SIM stays reserved. Not charged unless activated.']);
            }

            return $this->settle($order, $customer, $addTo);
        }
        if (! $created->ok() && ! $results) {
            return $this->abort($order, $customer, $addTo, 'The network did not create the line: '.$created->message());
        }

        // each line's answer by its enrollment (not trusted to come back in order); by position only without one
        $byEnroll = [];
        foreach ($results as $r) {
            $e = (string) (((array) (((array) $r)['data'] ?? []))['enrollment_id'] ?? '');
            if ($e !== '') {
                $byEnroll[strtoupper($e)] = (array) $r;
            }
        }
        foreach ($ols as $i => $ol) {
            $res = $byEnroll[strtoupper($enrolls[$i])] ?? (array) ($results[$i] ?? []);
            $d = (array) ($res['data'] ?? []);
            if (($d['enrollment_id'] ?? '') !== '' && strtoupper((string) $d['enrollment_id']) !== strtoupper($enrolls[$i])) {
                $res = ['msg_code' => 'NOMATCH', 'errors' => ['No answer for this line.']];
                $d = [];
            }
            $esim = self::esimOf($d);
            $lineOk = isset($res['msg_code']) ? $res['msg_code'] === 'RESTAPI000' : ($created->ok() && empty($res['errors']) && ! empty($d['enrollment_id']));
            $failed = ! $lineOk ? (implode(' ', Result::flatten($res['errors'] ?? [])) ?: (string) ($res['msg'] ?? 'No result for this line.'))
                : ($ol->is_esim && ($esim['ESIM_ALLOCATION_SUCCESS'] ?? 'Y') !== 'Y' ? trim('eSIM not assigned: '.($esim['DESCRIPTION'] ?? '')) : null);
            if ($failed !== null) {
                $ol->update(['status' => 'failed', 'lock_key' => null, 't5_enrollment_id' => $enrolls[$i],
                    'message' => mb_substr($failed.' Not charged.', 0, 255)]);

                continue;
            }
            $iccid = $ol->is_esim ? preg_replace('/\D/', '', (string) ($esim['ICCID'] ?? '')) : (string) $ol->iccid;
            $line = $this->newLine($customer, $ol, $lines[$i], $zip, $enrolls[$i], $ol->is_port ? 'porting' : 'pending_payment', $by, $order, $iccid,
                $ol->is_port ? (string) $ol->port_number : preg_replace('/\D/', '', (string) ($d['mdn'] ?? '')));
            $ol->update(['line_id' => $line->id, 't5_enrollment_id' => $enrolls[$i], 'iccid' => $iccid ?: $ol->iccid, 'status' => 'waiting']);
            LineEvent::create(['line_id' => $line->id, 'event' => 'activated', 'summary' => 'Created through Telgoo5 (enrollment '.$enrolls[$i].')',
                'detail' => ['order' => $order->id, 'plan_id' => $planIds[$i]], 'by' => mb_substr($by, 0, 150)]);
        }

        // after creation, line by line, as soon as each answer is in: top-up, Wi-Fi Calling, the number
        foreach ($ols as $ol) {
            $ol->refresh();
            if ($ol->status === 'waiting' && $ol->line) {
                $this->finish($ol, $c, $paid, true);
            }
        }

        return $this->settle($order, $customer, $addTo);
    }

    /** check_service_availability: a new enrollment ID for the ZIP, or '' */
    private function enrollment(string $zip): string
    {
        $r = $this->t5->call('/enrollment', ['action' => 'check_service_availability', 'zip_code' => $zip, 'enrollment_type' => 'NON_LIFELINE',
            'is_enrollment' => 'Y', 'external_transaction_id' => Bridge::txId('EN')], 50);
        if ($r->noAnswer()) {
            throw new Unavailable($r->message());
        }

        return $r->ok() ? strtoupper((string) $r->get('data.enrollment_id', '')) : '';
    }

    private function linePayload(array $l, OrderLine $ol, array $c, string $enrollmentId, string $planId): array
    {
        $p = (array) ($l['port'] ?? []);
        $pp = fn ($k, $own) => (string) (($p[$k] ?? null) ?: $own);

        return [
            'enrollment_id' => $enrollmentId,
            'password' => '', 'first_name' => $c['first_name'], 'middle_name' => '', 'last_name' => $c['last_name'],
            'alternate_phone_number' => $c['phone'], 'email' => $c['email'], 'pin' => '',
            'service_address_one' => $c['address1'], 'service_address_two' => $c['address2'], 'service_city' => $c['city'],
            'service_state' => $c['state'], 'service_zip' => $c['zip'],
            'plan_id' => $planId, 'device_id' => (string) $ol->imei,
            'sim' => $ol->is_esim ? '' : (string) $ol->iccid, 'esn' => $ol->is_esim ? '' : (string) $ol->iccid,
            'carrier' => (string) self::code($l['carrier']),
            'is_portin' => $ol->is_port ? 'Y' : 'N',
            'port_current_carrier' => (string) ($p['old_carrier'] ?? ''), 'port_first_name' => $pp('first_name', $c['first_name']),
            'port_last_name' => $pp('last_name', $c['last_name']), 'port_address_one' => $pp('street1', $c['address1']),
            'port_address_two' => $pp('street2', $c['address2']), 'port_city' => $pp('city', $c['city']), 'port_state' => $pp('state', $c['state']),
            'port_zip_code' => $pp('zip', $c['zip']), 'port_account_number' => (string) ($p['account'] ?? ''),
            'port_account_password' => (string) ($p['pin'] ?? ''), 'port_number' => (string) ($p['msisdn'] ?? ''),
            'enrollment_type' => $ol->is_esim ? 'SHIPMENT' : 'HANDOVER',
            'action' => null,
            'billing_address_one' => $c['address1'], 'billing_address_two' => $c['address2'], 'billing_city' => $c['city'],
            'billing_state' => $c['state'], 'billing_zip' => $c['zip'],
            'is_esim' => $ol->is_esim ? 'Y' : 'N',
            'child_invoice_number' => '', 'no_of_advance_month' => 0,
        ];
    }

    /** The eSIM block of a created line (an object, or under a "0" key on failure). */
    public static function esimOf(array $d): array
    {
        $e = $d['esim'] ?? [];
        if (! is_array($e)) {
            return [];
        }

        return isset($e['ICCID']) || isset($e['ESIM_ALLOCATION_SUCCESS']) ? $e : (array) ($e[0] ?? ($e['0'] ?? []));
    }

    private function newLine(Customer $customer, OrderLine $ol, array $l, string $zip, string $enrollment, string $status, string $by, Order $order,
        ?string $iccid = null, ?string $msisdn = null): Line
    {
        $msisdn = $msisdn !== null && strlen($msisdn) === 10 && ! Line::where('msisdn', $msisdn)->exists() ? $msisdn : null;

        return Line::create(['customer_id' => $customer->id, 'carrier_id' => $ol->carrier_id, 'plan_id' => $ol->plan_id, 'msisdn' => $msisdn,
            'iccid' => (string) ($iccid ?? $ol->iccid ?? ''), 'imei' => $ol->imei, 'zip' => $zip, 'status' => $status, 'managed_by' => 'telgoo5',
            't5_enrollment_id' => $enrollment, 'created_by' => mb_substr($by, 0, 150), 'label' => null]);
    }

    // ------------------------------------------------------------------ after creation (also the order watch)

    /**
     * A created line: its first top-up (once, only when Dispatched or Active), Wi-Fi Calling (first time), the number,
     * then its status. $first: right after creation (status read a few times); the watch reads it once.
     */
    public function finish(OrderLine $ol, array $c, bool $paid, bool $first = false): string
    {
        $line = $ol->line;
        if ($ol->is_port && $line->status === 'porting') {
            return $this->followPort($ol, $c, $paid);
        }
        $info = $this->info($ol);
        if ($paid && $ol->t5_funded_at === null) {
            $status = strtolower(trim((string) ($info['status'] ?? '')));
            for ($t = 1; $first && $t < 5 && ! in_array($status, ['dispatched', 'active'], true); $t++) {
                if (self::$pause > 0) {
                    sleep(self::$pause);
                }
                $info = $this->info($ol);
                $status = strtolower(trim((string) ($info['status'] ?? '')));
            }
            if (in_array($status, ['dispatched', 'active'], true) && $this->fund($ol, $c)) {
                $info = $this->info($ol);   // read again at once: Telgoo5 starts the line once the top-up is in
            }
        }
        if ($line->wifi_calling === null && (bool) config('services.telgoo5.carriers.'.$ol->carrier->code.'.wifi_calling')) {
            $line->update(['wifi_calling' => $this->wifiCalling($ol, $c, (bool) $ol->wifi_calling)]);
        }
        if ($ol->is_esim && Bridge::iccid($info) === null && $ol->t5_esim_tries < 3
            && ($ol->t5_tried_at === null || $ol->t5_tried_at->lt(now()->subHour()))) {
            $this->assignEsim($ol);
        }
        // the number: Telgoo5 gives it once the line starts
        for ($t = 1; $paid && $first && $ol->fresh()->t5_funded_at && $t <= 3 && ! $this->started($info); $t++) {
            if (self::$pause > 0) {
                sleep(self::$pause);
            }
            $info = $this->info($ol);
        }

        return $this->settleLine($ol->fresh(), $info, $paid);
    }

    /** customer_info of the order line's enrollment ([] when not found); Unavailable when Telgoo5 did not answer. */
    private function info(OrderLine $ol): array
    {
        return $this->bridge->info(['enrollment_id' => (string) $ol->t5_enrollment_id]) ?? [];
    }

    private function started(array $info): bool
    {
        return strcasecmp(trim((string) ($info['status'] ?? '')), 'Active') === 0 && strlen(Bridge::ten((string) ($info['mdn'] ?? ''))) === 10;
    }

    /** add_wallet to the line itself, the plan's price, CASH; at most 3 tries, never after a no-answer (it may have gone in). */
    private function fund(OrderLine $ol, array $c): bool
    {
        if ($ol->t5_funded_at !== null || $ol->t5_topup_tries >= 3) {
            return false;
        }
        $claimed = OrderLine::whereKey($ol->id)->whereNull('t5_funded_at')->where('t5_topup_tries', '<', 3)
            ->update(['t5_topup_tries' => $ol->t5_topup_tries + 1, 't5_tried_at' => now()]);
        if (! $claimed) {
            return false;
        }
        $cents = (int) $ol->retail_cents;
        $r = $this->t5->call('/wallet', ['action' => 'add_wallet', 'enrollment_id' => (string) $ol->t5_enrollment_id,
            'amount' => number_format($cents / 100, 2, '.', ''), 'payment_method' => 'CASH', 'card_type' => '', 'card_number' => '', 'cvv' => '',
            'expiration_month' => '', 'expiration_year' => '', 'name_on_card' => '', 'billing_state' => $c['state'], 'billing_city' => $c['city'],
            'billing_zip' => $c['zip'], 'billing_address1' => $c['address1'], 'billing_address2' => $c['address2'],
            'external_transaction_id' => Bridge::txId('AW', 'orderline:'.$ol->id.':'.($ol->t5_topup_tries + 1))], 50, true);
        $ok = $r->ok();
        if ($ok || $r->noAnswer()) {
            // a no-answer counts as sent: a second top-up could pay twice; staff check it (line attention)
            $ol->update(['t5_funded_at' => now()]);
        }
        LineEvent::create(['line_id' => $ol->line_id, 'event' => $ok ? 'topped_up' : 'step_failed',
            'summary' => $ok ? 'First top-up $'.number_format($cents / 100, 2).' through Telgoo5'
                : 'First top-up through Telgoo5 '.($r->noAnswer() ? 'got no answer (not sent again; check the wallet in Telgoo5)' : 'refused: '.mb_substr($r->message(), 0, 150)),
            'detail' => ['enrollment' => $ol->t5_enrollment_id, 'cents' => $cents], 'by' => 'telgoo5 activation']);
        if (! $ok && $r->noAnswer()) {
            $ol->line?->update(['attention' => 'The first top-up got no answer: check the line\'s wallet in Telgoo5 before topping it up again.']);
        }

        return $ok;
    }

    /** Wi-Fi Calling as the portal sets it: ON = OFF then ON (911 address); not wanted: OFF. 'on', 'off' or 'failed'. */
    private function wifiCalling(OrderLine $ol, array $c, bool $on): string
    {
        $send = fn (string $action) => $this->t5->call('/features', ['action' => 'change_feature', 'feature_code' => 'WFC', 'feature_action' => $action,
            'enrollment_id' => (string) $ol->t5_enrollment_id, 'address_one' => $c['address1'], 'address_two' => $c['address2'],
            'city' => $c['city'], 'state' => $c['state'], 'zip_code' => $c['zip'], 'external_transaction_id' => Bridge::txId('WF')], 50, true);
        $done = fn (Result $r, string $word) => $r->ok() || stripos($r->message(), 'already '.$word) !== false;
        if ($on) {
            $send('Inactive');
            $r = $send('Active');

            return $done($r, 'active') ? 'on' : 'failed';
        }

        return $done($send('Inactive'), 'inactive') ? 'off' : 'failed';
    }

    /** assign_esim for an eSIM line without one (at most 3 times, hourly). */
    private function assignEsim(OrderLine $ol): void
    {
        $ol->update(['t5_esim_tries' => $ol->t5_esim_tries + 1, 't5_tried_at' => now()]);
        $r = $this->t5->call('/customer', ['action' => 'assign_esim', 'enrollment_id' => (string) $ol->t5_enrollment_id,
            'external_transaction_id' => Bridge::txId('AE')], 60, true);
        $d = is_array($r->data['data'] ?? null) ? $r->data['data'] : [];
        $e = isset($d['ICCID']) ? $d : (array) ($d['data'] ?? []);
        if (($e['ESIM_ALLOCATION_SUCCESS'] ?? 'N') === 'Y' && ! empty($e['ICCID'])) {
            $iccid = preg_replace('/\D/', '', (string) $e['ICCID']);
            $ol->update(['iccid' => $iccid]);
            $ol->line?->update(['iccid' => $iccid]);
        }
    }

    /** A port line: query_portin; complete and Dispatched / Active: the top-up, then like any line. Otherwise checked again in 15 minutes. */
    private function followPort(OrderLine $ol, array $c, bool $paid): string
    {
        $r = $this->t5->call('/port', ['enroll_id' => (string) $ol->t5_enrollment_id, 'esn' => (string) $ol->iccid, 'mdn' => (string) $ol->port_number,
            'carrier' => (string) self::code($ol->carrier), 'action' => 'query_portin', 'request_name' => 'port', 'external_transaction_id' => Bridge::txId('QP')], 50);
        $text = trim((string) ($r->get('data.DESCRIPTION') ?? $r->get('errors.DESCRIPTION') ?? ''));
        $text = preg_replace('/^QueryPortin:\s*(Portin Status\s*-\s*)?/i', '', $text);
        if (! ($r->ok() && strtoupper($text) === 'COMPLETE')) {
            $resolution = stripos($text, 'resolution') !== false;
            $ol->update(['status' => 'port_pending', 'next_check_at' => now()->addMinutes(15),
                'message' => mb_substr($resolution ? 'Port needs a fix: '.str_replace(['ResolutionRequired~', '_'], ['', ' '], $text).' Correct it with Port fix.'
                    : 'Port submitted'.($text !== '' ? ' ('.$text.')' : '').': the line activates when the number moves.', 0, 255)]);

            return 'waiting';
        }
        $ol->line->update(['status' => 'pending_payment']);
        LineEvent::create(['line_id' => $ol->line_id, 'event' => 'ported', 'summary' => 'Port complete (Telgoo5)', 'by' => 'telgoo5 activation']);

        return $this->finish($ol->fresh(), $c, $paid);
    }

    /** The line's status from Telgoo5: started (Active with a number) or waiting (watched while paid). */
    private function settleLine(OrderLine $ol, array $info, bool $paid): string
    {
        $line = $ol->line;
        if ($this->started($info)) {
            $mdn = Bridge::ten((string) $info['mdn']);
            $iccid = Bridge::iccid($info) ?? $line->iccid;
            $line->update(['status' => 'active', 'msisdn' => Line::where('msisdn', $mdn)->where('id', '!=', $line->id)->exists() ? $line->msisdn : $mdn,
                'iccid' => (string) $iccid, 'activated_at' => $line->activated_at ?? now(), 't5_checked_at' => now()]);
            $ol->update(['status' => 'active', 'msisdn' => $mdn, 'iccid' => $iccid, 'next_check_at' => null,
                'message' => 'Activated.'.($ol->checks > 0 ? ' (completed by the order watch)' : '')]);

            return 'activated';
        }
        $st = trim((string) ($info['status'] ?? ''));
        $why = match (true) {
            ! $paid => 'Created; waiting for payment (top up the line).',
            $ol->t5_funded_at === null => 'Created; the first top-up goes in as soon as the network allows it'.($st !== '' ? ' (now '.$st.')' : '').'.',
            $ol->is_esim && Bridge::iccid($info) === null => 'Created and paid; waiting for the network to assign the eSIM.',
            default => 'Created and paid; waiting for the network to start the line and give its number.',
        };
        $ol->update(['status' => 'waiting', 'msisdn' => $line->msisdn, 'message' => mb_substr($why, 0, 255),
            'next_check_at' => $paid ? now()->add(\App\Orders\OrderWatch::interval($ol->created_at)) : null]);

        return 'waiting';
    }

    /**
     * The order watch, for a line created through Telgoo5. checking: was it created? (finished if so; after the no-answer
     * minutes: not activated, SIM freed). waiting / port_pending: finished as far as Telgoo5 allows.
     */
    public function watch(OrderLine $ol): string
    {
        $order = $ol->order;
        $customer = $order->customerRecord;
        $c = ['first_name' => (string) $customer?->first_name, 'last_name' => (string) $customer?->last_name, 'email' => (string) $customer?->email,
            'phone' => (string) $customer?->phone, 'address1' => (string) $customer?->address1, 'address2' => (string) $customer?->address2,
            'city' => (string) $customer?->city, 'state' => (string) $customer?->state, 'zip' => (string) ($customer?->zip ?: $ol->line?->zip)];
        if ($ol->status === 'checking') {
            $info = $this->info($ol);
            if ($info === [] || in_array(strtolower(trim((string) ($info['status'] ?? ''))), ['', 'inactive', 'pending'], true)) {
                if ($ol->created_at->diffInMinutes(now()) >= (int) Settings::get('activation.noanswer_minutes')) {
                    $ol->line?->update(['status' => 'failed', 'attention' => null]);
                    $ol->update(['status' => 'failed', 'lock_key' => null, 'next_check_at' => null,
                        'message' => 'Not created by the network in time (enrollment '.$ol->t5_enrollment_id.'). Not charged; the SIM can be used again.']);

                    return 'failed';
                }
                $ol->update(['next_check_at' => now()->addMinute()]);

                return 'waiting';
            }
            $ol->line?->update(['status' => 'pending_payment']);
            $ol->update(['status' => 'waiting']);
            LineEvent::create(['line_id' => $ol->line_id, 'event' => 'activated', 'summary' => 'Found created in Telgoo5 after a no-answer (enrollment '.$ol->t5_enrollment_id.')',
                'by' => 'orders:watch']);
        }

        return $this->finish($ol->fresh(), $c, (bool) $order->paid);
    }

    /**
     * Add a Line to an account still run by Telgoo5 (as the portal's Add a Line): found by phone number or enrollment ID,
     * Active only. The new lines' parent is the enrollment of the number (or enrollment) given. The account is kept in the
     * BSS (run by Telgoo5); null when not found, not Active, or when new lines do not go through Telgoo5.
     */
    public function account(string $q): ?Customer
    {
        if (! $this->on()) {
            return null;
        }
        $q = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $q));
        $by = Bridge::ten($q) !== '' ? ['mdn' => Bridge::ten($q)] : (preg_match('/^[A-Z]{1,6}\d{3,12}$/', $q) ? ['enrollment_id' => $q] : null);
        if ($by === null) {
            return null;
        }
        try {
            $d = $this->bridge->info($by);
        } catch (Unavailable) {
            return null;
        }
        if ($d === null || strcasecmp(trim((string) ($d['status'] ?? '')), 'Active') !== 0) {
            return null;
        }
        $e = strtoupper((string) $d['enrollment_id']);
        $line = Line::where('t5_enrollment_id', $e)->orWhere('msisdn', Bridge::ten((string) ($d['mdn'] ?? '')) ?: '-')->first();
        if ($line?->customer) {
            return $line->customer->t5_enrollment_id ? $line->customer : tap($line->customer)->update(['t5_enrollment_id' => $e]);
        }
        $u = fn (string $k) => trim((string) ($d[$k] ?? ''));

        return Customer::where('t5_enrollment_id', $e)->first() ?? Customer::create([
            'first_name' => ucwords(strtolower($u('first_name'))) ?: 'Customer', 'last_name' => ucwords(strtolower($u('last_name'))) ?: '-',
            'email' => strtolower($u('email_id')) ?: null, 'phone' => Bridge::ten($u('alternate_mobile_no')) ?: null,
            'address1' => $u('service_address_one') ?: null, 'address2' => $u('service_address_two') ?: null, 'city' => $u('service_city') ?: null,
            'state' => strtoupper($u('service_state')) ?: null, 'zip' => substr(preg_replace('/\D/', '', $u('service_zip') ?: $u('zip_code')), 0, 5) ?: null,
            'pin' => \App\Customers\CustomerForm::generatePin(), 'status' => 'active', 'created_by' => 'telgoo5 bridge (Add a Line)',
            'managed_by' => 'telgoo5', 't5_enrollment_id' => $e, 't5_customer_id' => $u('customer_id') ?: null]);
    }

    // ------------------------------------------------------------------ order end

    private function settle(Order $order, Customer $customer, ?Customer $addTo): Order
    {
        $order->refreshStatus();
        $ok = $order->lines()->whereIn('status', ['active', 'waiting', 'port_pending', 'checking'])->exists();
        if (! $addTo) {
            if ($order->lines()->whereIn('status', ['active', 'waiting'])->exists()) {
                $customer->update(['status' => 'active']);
            } elseif (! $ok) {
                Line::where('customer_id', $customer->id)->delete();
                $order->update(['customer_id' => null]);
                $customer->delete();
            }
        }

        return $order->fresh(['lines.carrier', 'lines.plan', 'lines.line']);
    }

    private function abort(Order $order, Customer $customer, ?Customer $addTo, string $why): Order
    {
        $order->lines()->update(['status' => 'failed', 'lock_key' => null, 'message' => mb_substr($why.' Not charged.', 0, 255)]);

        return $this->settle($order, $customer, $addTo);
    }
}
