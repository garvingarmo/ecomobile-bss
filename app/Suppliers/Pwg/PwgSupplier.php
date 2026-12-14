<?php

namespace App\Suppliers\Pwg;

use App\Suppliers\ActivationRequest;
use App\Suppliers\Address;
use App\Suppliers\NotConfirmedYet;
use App\Suppliers\Outcome;
use App\Suppliers\PortRequest;
use App\Suppliers\Supplier;
use App\Suppliers\SupplierResult;

/**
 * PWG (T-Mobile network) behind the Supplier interface. Lookups first (QuerySIM, GetServiceInfo); changes are added
 * one by one from PWG's document and tested on the server.
 */
class PwgSupplier implements Supplier
{
    public function __construct(private readonly Client $client) {}

    public function code(): string
    {
        return 'pwg';
    }

    /**
     * data: iccid, status (available, in_use, ... lower-case of ICCIDSTATUS), activation_eligible, wifi_calling_eligible,
     * created, expires, puk1, puk2.
     *
     * The PUKs are for EcoMobile's team (owner, Dec 3 2026): kept encrypted (call log `response_full`, the SIM's inventory
     * record), never in masked logs or dealer-facing answers.
     */
    public function querySim(string $iccid): SupplierResult
    {
        $raw = $this->client->query('QuerySIM', ['esn' => $iccid]);

        return $this->neutral($raw, fn (array $r) => [
            'iccid' => Client::text($r['SIM'] ?? $iccid),
            'status' => strtolower(Client::text($r['ICCIDSTATUS'] ?? '')),
            'activation_eligible' => self::yes($r['ACTIVATIONELIGIBLE'] ?? null),
            'wifi_calling_eligible' => self::yes($r['WFCEligible'] ?? null),
            'created' => Client::text($r['CREATEDATE'] ?? '') ?: null,
            'expires' => Client::text($r['EXPIRATIONDATE'] ?? '') ?: null,
            'puk1' => self::orNull($r['PUK1'] ?? null),
            'puk2' => self::orNull($r['PUK2'] ?? null),
        ]);
    }

    /**
     * data: msisdn, iccid, imei, status, bill_cycle_day, plan_code, plan_name, plan_valid_to, balance{talk,text,data}
     * (units as PWG reports them: to be confirmed on the server), features (SOC codes).
     */
    public function lineInquiry(string $msisdn): SupplierResult
    {
        $raw = $this->client->query('GetServiceInfo', ['mdn' => $msisdn]);

        return $this->neutral($raw, function (array $r) {
            $detail = $r['BALANCEDETAIL'] ?? [];
            $purchases = self::list($detail['PURCHASE'] ?? []);

            // The base plan is the purchase whose balance runs the longest.
            $plan = null;
            $validTo = null;
            foreach ($purchases as $p) {
                foreach (self::list($p['BALANCES'] ?? []) as $b) {
                    $to = Client::text($b['VALIDTO'] ?? '');
                    if ($to !== '' && ($validTo === null || $to > $validTo)) {
                        [$validTo, $plan] = [$to, $p];
                    }
                }
            }

            $total = $detail['TOTALBALANCE'] ?? [];
            $e911 = $r['e911Address'] ?? [];

            return [
                // PWG's two states (owner, Dec 14 2026: both shown, as on PWG's portal): the network's and the OCS (billing) one
                'carrier_status' => Client::text($r['status'] ?? '') ?: null,
                'ocs_status' => Client::text($detail['SUBSCRIBERSTATE'] ?? '') ?: null,
                'hotline_number' => Client::text($detail['HOTLINENUMBER'] ?? '') ?: null,
                'billing_code' => Client::text($detail['BILLINGCODE'] ?? '') ?: null,
                'rate_plan' => is_array($r['plan'] ?? null) ? (Client::text($r['plan']['plan'] ?? '') ?: null) : null,
                'purchases' => array_map(fn ($p) => [
                    'name' => Client::text($p['TARIFFNAME'] ?? ''), 'code' => Client::text($p['PLANCODE'] ?? ''), 'id' => Client::text($p['PURCHASEID'] ?? ''),
                    'balances' => array_map(fn ($b) => ['uom' => Client::text($b['UOM'] ?? ''), 'balance' => Client::text($b['BALANCE'] ?? ''), 'subscription' => Client::text($b['SUBSCRIPTIONID'] ?? '') ?: null,
                        'from' => Client::text($b['VALIDFROM'] ?? '') ?: null, 'to' => Client::text($b['VALIDTO'] ?? '') ?: null], self::list($p['BALANCES'] ?? [])),
                ], $purchases),
                'e911' => is_array($e911) && Client::text($e911['street1'] ?? '') !== '' ? trim(implode(', ', array_filter([Client::text($e911['street1'] ?? ''), Client::text($e911['street2'] ?? ''),
                    Client::text($e911['city'] ?? ''), trim(Client::text($e911['state'] ?? '').' '.Client::text($e911['zip'] ?? ''))]))) : null,
                'msisdn' => Client::text($r['mdn'] ?? ''),
                'iccid' => Client::text($r['sim'] ?? ''),
                'imei' => Client::text($r['IMEI'] ?? '') ?: null,
                'status' => strtolower(Client::text($r['status'] ?? ($detail['SUBSCRIBERSTATE'] ?? ''))),
                'bill_cycle_day' => Client::text($r['billCycleDay'] ?? '') ?: null,
                'plan_code' => $plan ? Client::text($plan['PLANCODE'] ?? '') : null,
                'plan_name' => $plan ? Client::text($plan['TARIFFNAME'] ?? '') : null,
                'plan_valid_to' => $validTo,
                'balance' => [
                    'talk' => self::orNull($total['TALK'] ?? null),
                    'text' => self::orNull($total['TEXT'] ?? null),
                    'data' => self::orNull($total['DATA'] ?? null),
                ],
                'features' => array_values(array_filter(array_map(
                    fn ($s) => Client::text($s['soc'] ?? ''), self::list($r['socs'] ?? [])))),
            ];
        });
    }

    /**
     * Activate, as PWG's API document (10/23/2023, 3.6) has it: esn, planId, zip, BillingCode (decision 30) and the
     * E911ADDRESS block. With the E911 address PWG adds Wi-Fi Calling when the plan has it; without it the line is
     * activated with the warning "Failed To Add WFC..." (then AddWFC). PWG's Activate takes no name or IMEI.
     * data: msisdn, iccid, status.
     */
    public function activate(ActivationRequest $request): SupplierResult
    {
        $raw = $this->client->change('Activate', array_filter([
            'esn' => $request->iccid, 'planId' => $request->planCode, 'zip' => $request->zip,
            'BillingCode' => $request->billingCode, 'E911ADDRESS' => self::e911Block($request->e911),
        ], fn ($v) => $v !== null && $v !== ''));

        return $this->neutral($raw, fn (array $r) => [
            'msisdn' => self::first($r, ['mdn', 'MDN', 'MSISDN', 'msisdn']),
            'iccid' => self::first($r, ['esn', 'ESN', 'SIM', 'sim']) ?? $request->iccid,
            'status' => 'active',
        ]);
    }

    /**
     * QueryDevice (IMEI, PWG API doc 3.27), read-only. PWG's rule: supported when NETWORKTECHNOLOGY is LTE or 5G and, for
     * voice, VOLTECOMPATIBLE and VOLTEEMERGENCYCALLING are YES; 2G / 3G / 4G / Wired / Not Available are not supported.
     */
    public function queryDevice(string $imei): SupplierResult
    {
        $raw = $this->client->query('QueryDevice', ['IMEI' => $imei]);

        return $this->neutral($raw, function (array $r) {
            $v = fn (string $k) => strtoupper(Client::text($r[$k] ?? ''));
            $tech = $v('NETWORKTECHNOLOGY');
            $techOk = in_array($tech, ['LTE', '5G'], true) || str_contains($tech, '5G');
            $volte = $v('VOLTECOMPATIBLE') === 'YES';
            $e911 = $v('VOLTEEMERGENCYCALLING') === 'YES';
            $esim = $v('ESIM');
            $supported = $techOk && $volte && $e911;

            return ['supported' => $supported, 'esim' => $esim !== '' && ! str_contains($esim, 'NOT') && $esim !== 'NO',
                'wifi_calling' => $v('WIFICOMPATIBLE') === 'YES' || $v('VOWIFI') === 'YES', 'volte' => $volte,
                'make' => Client::text($r['MANUFACTURER'] ?? ''), 'model' => Client::text($r['MARKETINGNAME'] ?? $r['MODEL'] ?? ''), 'technology' => $tech,
                // everything PWG says about the phone, for the Lines tab's phone check (owner, Dec 14 2026)
                'details' => collect($r)->reject(fn ($v, $k) => is_array($v) || in_array($k, ['statusCode', 'description', 'session'], true))
                    ->map(fn ($v) => Client::text($v))->filter(fn ($v) => $v !== '')->all(),
                'reason' => $supported ? null : ($techOk ? 'This phone does not support VoLTE calling on the network.' : 'This phone does not work on the network ('.($tech ?: 'unknown technology').').')];
        });
    }

    /** ValidatePort (mdn, sim): port-in eligibility, read-only (PWG API doc 3.17). */
    public function validatePort(string $msisdn, string $iccid): SupplierResult
    {
        $raw = $this->client->query('ValidatePort', ['mdn' => $msisdn, 'sim' => $iccid]);

        return $this->neutral($raw, fn (array $r) => ['eligible' => true,
            'description' => self::first($r, ['description', 'DESCRIPTION']) ?? '']);
    }

    /**
     * ActivatePortin (3.18): activityType Conversion, esn (the new SIM), planId, BillingCode, portInfo (mdn, authorizedBy,
     * billing name and address, E911ADDRESS, oldProvider account and password). The answer only says the port started
     * (e.g. "INTER"); QueryPortInStatus follows it.
     */
    public function portIn(PortRequest $request): SupplierResult
    {
        [$number, $name, $direction] = $request->street();
        $b = $request->billing;
        $raw = $this->client->change('ActivatePortin', array_filter([
            'activityType' => 'Conversion',
            'esn' => $request->line->iccid,
            'planId' => $request->line->planCode,
            'BillingCode' => $request->line->billingCode,
            'portInfo' => array_filter([
                'mdn' => $request->msisdn,
                'authorizedBy' => $request->authorizedBy,
                'billing' => ['firstName' => $request->firstName, 'lastName' => $request->lastName, 'address' => [
                    'streetNumber' => $number, 'streetName' => $name, 'streetDirection' => $direction, 'line2' => (string) $b->street2,
                    'city' => $b->city, 'state' => $b->state, 'zip' => $b->zip]],
                'E911ADDRESS' => self::e911Block($request->line->e911),
                'oldProvider' => ['account' => $request->accountNumber, 'password' => $request->pin],
            ], fn ($v) => $v !== null),
        ], fn ($v) => $v !== null && $v !== ''));

        return $this->neutral($raw, fn (array $r) => [
            'msisdn' => self::first($r, ['mdn', 'MDN']) ?? $request->msisdn,
            'iccid' => self::first($r, ['sim', 'esn', 'SIM']) ?? $request->line->iccid,
            'status' => 'porting',
            'description' => self::first($r, ['description', 'DESCRIPTION']) ?? '',
        ]);
    }

    /** QueryPortInStatus (mdn, 3.19). The status is in description (e.g. RESOLUTION REQUIRED). */
    public function queryPortIn(string $msisdn): SupplierResult
    {
        $raw = $this->client->query('QueryPortInStatus', ['mdn' => $msisdn]);

        return $this->neutral($raw, function (array $r) {
            $d = self::first($r, ['description', 'DESCRIPTION', 'status', 'STATUS']) ?? '';

            return ['status' => self::portStatus($d), 'description' => $d];
        });
    }

    /** PWG's port-in wording → our status. */
    public static function portStatus(string $description): string
    {
        $d = strtoupper($description);

        return match (true) {
            str_contains($d, 'RESOLUTION') => 'resolution_required',
            str_contains($d, 'CANCEL') => 'cancelled',
            str_contains($d, 'COMPLETE') || $d === 'SUCCESS' || str_contains($d, 'PORTED') => 'completed',
            str_contains($d, 'CONFIRM') => 'confirmed',
            str_contains($d, 'DELAY') => 'delayed',
            str_contains($d, 'PENDING') || str_contains($d, 'PROGRESS') || str_contains($d, 'SUBMIT') || $d === 'INTER' => 'pending',
            default => 'unknown',
        };
    }

    /** ModifyPortIn (3.20): corrected port details (portInputChanges). */
    public function modifyPortIn(PortRequest $request, ?string $orderId = null): SupplierResult
    {
        [$number, $name, $direction] = $request->street();
        $b = $request->billing;
        $raw = $this->client->change('ModifyPortIn', array_filter([
            'orderId' => $orderId,
            'portInputChanges' => array_filter([
                'mdn' => $request->msisdn, 'esn' => $request->line->iccid, 'authorizedBy' => $request->authorizedBy,
                'oldProvider' => ['account' => $request->accountNumber, 'password' => $request->pin],
                'billing' => ['firstName' => $request->firstName, 'lastName' => $request->lastName, 'address' => [
                    'streetNumber' => $number, 'streetName' => $name, 'streetDirection' => $direction, 'line2' => (string) $b->street2,
                    'city' => $b->city, 'state' => $b->state, 'zip' => $b->zip]],
                'e911Address' => self::e911Block($request->line->e911, true),
            ], fn ($v) => $v !== null),
        ], fn ($v) => $v !== null && $v !== ''));

        return $this->neutral($raw, fn (array $r) => ['msisdn' => $request->msisdn,
            'description' => self::first($r, ['status', 'description', 'DESCRIPTION']) ?? '']);
    }

    /** CancelPortIn (mdn, sim, 3.20). */
    public function cancelPortIn(string $msisdn, string $iccid): SupplierResult
    {
        $raw = $this->client->change('CancelPortIn', ['mdn' => $msisdn, 'sim' => $iccid]);

        return $this->neutral($raw, fn (array $r) => ['msisdn' => $msisdn, 'description' => self::first($r, ['description', 'DESCRIPTION']) ?? '']);
    }

    /** Purchase (mdn, planId, E911ADDRESS): a new period of the plan (3.11). */
    public function purchasePlan(string $msisdn, string $planCode, ?Address $e911 = null): SupplierResult
    {
        $raw = $this->client->change('Purchase', array_filter(['mdn' => $msisdn, 'planId' => $planCode, 'E911ADDRESS' => self::e911Block($e911)]));

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'plan_code' => $planCode]);
    }

    /** ChangePlan (mdn, sim, newplanID, E911ADDRESS), e.g. to plan 888 "SUSPEND Plan" and back (3.12, decision 33). */
    public function changePlan(string $msisdn, string $iccid, string $planCode, ?Address $e911 = null): SupplierResult
    {
        $raw = $this->client->change('ChangePlan', array_filter(['mdn' => $msisdn, 'sim' => $iccid, 'newplanID' => $planCode,
            'E911ADDRESS' => self::e911Block($e911)]));

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'plan_code' => $planCode]);
    }

    /** ChangeBillingCode (mdn, billingcode): the PWG cost plan code (API document, ChangeBillingCode). */
    public function changeBillingCode(string $msisdn, string $code): SupplierResult
    {
        $raw = $this->client->change('ChangeBillingCode', ['mdn' => $msisdn, 'billingcode' => $code]);

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'billing_code' => $code]);
    }

    /** UpdateE911Address (mdn, esn, e911Address) (3.29). */
    public function updateE911(string $msisdn, Address $address, ?string $iccid = null): SupplierResult
    {
        $raw = $this->client->change('UpdateE911Address', array_filter(['mdn' => $msisdn, 'esn' => $iccid, 'e911Address' => self::e911Block($address, lower: true)]));

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn]);
    }

    /** AddWFC (mdn, esn, e911Address) (3.28): Wi-Fi Calling when it was not added with the plan. */
    public function addWifiCalling(string $msisdn, string $iccid, Address $address): SupplierResult
    {
        $raw = $this->client->change('AddWFC', ['mdn' => $msisdn, 'esn' => $iccid, 'e911Address' => self::e911Block($address, lower: true)]);

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'wifi_calling' => true]);
    }

    /** PWG's API document (10/23/2023) has no request to remove Wi-Fi Calling: to ask PWG. */
    public function removeWifiCalling(string $msisdn, string $iccid): SupplierResult
    {
        throw new \App\Suppliers\NotConfirmedYet('PWG has no request to remove Wi-Fi Calling in its API document: ask PWG for one (or remove it in PWG\'s portal, Features).');
    }

    /** The E911 address block: STREET1... on Activate / Purchase / ChangePlan, street1... on AddWFC / UpdateE911Address. */
    private static function e911Block(?Address $a, bool $lower = false): ?array
    {
        if ($a === null) {
            return null;
        }
        $block = array_filter(['STREET1' => $a->street1, 'STREET2' => $a->street2, 'CITY' => $a->city, 'STATE' => $a->state, 'ZIP' => $a->zip],
            fn ($v) => $v !== null && $v !== '');

        return $lower ? array_change_key_case($block, CASE_LOWER) : $block;
    }

    /** Hotline (mdn, hotlineNumber, hotlineChargeable 0 = free): the number from the carrier's settings (3.9). */
    public function suspend(string $msisdn): SupplierResult
    {
        $c = \App\Models\Carrier::where('code', 'pwg')->first();
        $number = preg_replace('/\D/', '', (string) $c?->setting('hotline_number'));
        if ($number === '') {
            throw new \RuntimeException('PWG: set the hotline number in Carriers → PWG → Settings first.');
        }

        $raw = $this->client->change('Hotline', ['mdn' => $msisdn, 'hotlineNumber' => $number, 'hotlineChargeable' => '0']);   // 0 = free

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'status' => 'hotlined']);
    }

    /** RemoveHotline (mdn). */
    public function restore(string $msisdn): SupplierResult
    {
        $raw = $this->client->change('RemoveHotline', ['mdn' => $msisdn]);

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'status' => 'active']);
    }

    /** Disconnect (3.7): mdn, ESN (the SIM). */
    public function deactivate(string $msisdn, ?string $iccid = null): SupplierResult
    {
        $raw = $this->client->change('Disconnect', array_filter(['mdn' => $msisdn, 'ESN' => $iccid]));

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'status' => 'deactivated']);
    }

    /** SwapESN (3.6): mdn, newesn, oldesn. */
    public function swapSim(string $msisdn, string $oldIccid, string $newIccid): SupplierResult
    {
        $raw = $this->client->change('SwapESN', ['mdn' => $msisdn, 'newesn' => $newIccid, 'oldesn' => $oldIccid]);

        return $this->neutral($raw, fn (array $r) => ['msisdn' => $msisdn, 'iccid' => self::first($r, ['esn', 'ESN']) ?? $newIccid]);
    }

    /** SwapMDN (3.5): mdn, sim, imei (optional), newZip; the answer's NewMDN. */
    public function changeNumber(string $msisdn, string $iccid, string $zip, ?string $imei = null): SupplierResult
    {
        $raw = $this->client->change('SwapMDN', array_filter(['mdn' => $msisdn, 'sim' => $iccid, 'imei' => $imei, 'newZip' => $zip], fn ($v) => $v !== null && $v !== ''));

        return $this->neutral($raw, fn (array $r) => ['msisdn' => preg_replace('/\D/', '', (string) self::first($r, ['NewMDN', 'newMDN', 'newmdn']))]);
    }

    /** Reconnect (3.8): mdn, ESN, imei, plan, zip, BillingCode, E911ADDRESS. */
    public function reconnect(string $msisdn, string $iccid, string $planCode, string $zip, ?string $billingCode = null, ?Address $e911 = null): SupplierResult
    {
        $raw = $this->client->change('Reconnect', array_filter(['mdn' => $msisdn, 'ESN' => $iccid, 'plan' => $planCode, 'zip' => $zip,
            'BillingCode' => $billingCode, 'E911ADDRESS' => self::e911Block($e911)], fn ($v) => $v !== null && $v !== '' && $v !== []));

        return $this->neutral($raw, fn (array $r) => ['msisdn' => $msisdn, 'iccid' => self::first($r, ['esn', 'ESN']) ?? $iccid, 'status' => 'active']);
    }

    /**
     * GetESIMProfile (3.36), read-only: sim, eSimBrand PWGQR. The answer's activationCode (1$smdp$matching) is what the
     * QR holds, given here with the LPA: prefix phones expect. Masked in the call log (CallLog::HIDE).
     */
    public function esimProfile(string $iccid): SupplierResult
    {
        $raw = $this->client->query('GetESIMProfile', ['sim' => $iccid, 'eSimBrand' => 'PWGQR']);

        return $this->neutral($raw, function (array $r) {
            $code = Client::text($r['activationCode'] ?? '');
            if ($code !== '' && ! str_starts_with(strtoupper($code), 'LPA:')) {
                $code = 'LPA:'.$code;
            }

            return ['esim' => $code !== '', 'activation_code' => $code ?: null, 'matching_id' => self::orNull($r['matchingId'] ?? null),
                'state' => self::orNull($r['profileState'] ?? null), 'profile_type' => self::orNull($r['profileType'] ?? null)];
        });
    }

    /** QueryUsage (3.24), read-only: the data allowance at the network (type, limit, used, usage status). */
    public function queryUsage(string $msisdn): SupplierResult
    {
        $raw = $this->client->query('QueryUsage', ['mdn' => $msisdn]);

        return $this->neutral($raw, fn (array $r) => ['account_status' => self::orNull($r['ACCOUNTSTATUS'] ?? null), 'soc' => self::orNull($r['SOC'] ?? null),
            'type' => self::orNull($r['TYPE'] ?? null), 'limit' => self::orNull($r['LIMIT'] ?? null), 'used' => self::orNull($r['USED'] ?? null),
            'usage_status' => self::orNull($r['USAGESTATUS'] ?? null)]);
    }

    /** QueryHLR (3.14), read-only: mdn, sim. */
    public function queryHlr(string $msisdn, string $iccid): SupplierResult
    {
        $raw = $this->client->query('QueryHLR', ['mdn' => $msisdn, 'sim' => $iccid]);

        return $this->neutral($raw, fn (array $r) => ['msisdn' => Client::text($r['mdn'] ?? '') ?: $msisdn, 'iccid' => Client::text($r['sim'] ?? '') ?: $iccid,
            'imei' => Client::text($r['IMEI'] ?? '') ?: null, 'imsi' => Client::text($r['IMSI'] ?? '') ?: null,
            'sim_status' => Client::text($r['SIMSTATUS'] ?? '') ?: null,
            'features' => array_values(array_filter(array_map(fn ($s) => Client::text($s['soc'] ?? ''), self::list($r['socs'] ?? []))))]);
    }

    /** ResetVoicemailPassword (3.15): mdn, sim. */
    public function resetVoicemail(string $msisdn, string $iccid): SupplierResult
    {
        return $this->neutral($this->client->change('ResetVoicemailPassword', ['mdn' => $msisdn, 'sim' => $iccid]), fn () => ['msisdn' => $msisdn]);
    }

    /** ResetVoicemailLanguage (3.32): mdn, sim, language ENGL / SPAN. */
    public function voicemailLanguage(string $msisdn, string $iccid, string $language): SupplierResult
    {
        return $this->neutral($this->client->change('ResetVoicemailLanguage', ['mdn' => $msisdn, 'sim' => $iccid, 'language' => $language === 'es' ? 'SPAN' : 'ENGL']),
            fn () => ['msisdn' => $msisdn, 'language' => $language]);
    }

    /** CancelDeviceLocation (3.23): mdn, esn. */
    public function cancelDeviceLocation(string $msisdn, string $iccid): SupplierResult
    {
        return $this->neutral($this->client->change('CancelDeviceLocation', ['mdn' => $msisdn, 'esn' => $iccid]), fn () => ['msisdn' => $msisdn]);
    }

    /** The BSS unit and PWG's: uom and how many of PWG's units one BSS unit is. */
    private const ADJUST_UNITS = ['minutes' => ['SECOND', 60], 'messages' => ['EVENT', 1], 'data_mb' => ['BYTE', 1048576]];

    /**
     * AdjustBalance (single subscription): mdn, subscriptionId, uom, amount (negative removes). The subscription is the
     * active purchase holding that balance, read from GetServiceInfo just before (PWG: "active subscription ID only").
     * data: remaining (in the BSS unit, when known), adjustment.
     */
    public function adjustBalance(string $msisdn, string $iccid, string $unit, int $amount): SupplierResult
    {
        [$uom, $per] = self::ADJUST_UNITS[$unit] ?? throw new \InvalidArgumentException("Unknown unit {$unit}.");
        $info = $this->lineInquiry($msisdn);
        if (! $info->ok()) {
            return $info;
        }
        $sub = null;
        $now = (string) now()->format('Y-m-d H:i:s');
        foreach ((array) $info->get('purchases') as $p) {
            foreach ((array) ($p['balances'] ?? []) as $b) {
                if (strtoupper((string) $b['uom']) === $uom && ! str_starts_with((string) $b['to'], '0000') && (string) $b['to'] > $now) {
                    $sub = ['id' => self::subscriptionOf($p, $b), 'balance' => (float) $b['balance']];
                }
            }
        }
        if ($sub === null || $sub['id'] === '') {
            return new SupplierResult(Outcome::Failed, $info->transactionId, errorCode: 'NO-ACTIVE-PLAN',
                errorMessage: 'No active plan at the carrier holds this balance (a balance can only be changed on a running plan)');
        }
        $raw = $this->client->change('AdjustBalance', ['mdn' => $msisdn, 'subscriptionId' => $sub['id'], 'uom' => $uom, 'amount' => (string) ($amount * $per)]);

        return $this->neutral($raw, fn () => ['remaining' => (int) floor(max(0, $sub['balance'] + $amount * $per) / $per), 'adjustment' => $amount]);
    }

    /**
     * AdjustBalance with expiryDate only, on each subscription of the running plan (PWG's document gives the date as
     * YYYY-MM-DD in its table and MM-DD-YYYY in its note: $format picks, owner testing Dec 14 2026). The line is read
     * again after, so the answer says which date PWG now holds. data: valid_to.
     */
    public function adjustExpiry(string $msisdn, \DateTimeInterface $date, string $format = 'Y-m-d'): SupplierResult
    {
        $info = $this->lineInquiry($msisdn);
        if (! $info->ok()) {
            return $info;
        }
        $now = (string) now()->format('Y-m-d H:i:s');
        $subs = [];
        foreach ((array) $info->get('purchases') as $p) {
            foreach ((array) ($p['balances'] ?? []) as $b) {
                if (! str_starts_with((string) $b['to'], '0000') && (string) $b['to'] > $now) {
                    $subs[self::subscriptionOf($p, $b)] = true;
                }
            }
        }
        $subs = array_filter(array_keys($subs), fn ($id) => $id !== '');
        if ($subs === []) {
            return new SupplierResult(Outcome::Failed, $info->transactionId, errorCode: 'NO-ACTIVE-PLAN',
                errorMessage: 'No running plan at the carrier to change (an expiry can only be changed on a running plan)');
        }
        $raw = null;
        foreach ($subs as $id) {
            $raw = $this->client->change('AdjustBalance', ['mdn' => $msisdn, 'subscriptionId' => $id, 'expiryDate' => $date->format($format)]);
            if ($raw->outcome !== Outcome::Success && $raw->outcome !== Outcome::Warning) {
                return $raw;
            }
        }
        $after = $this->lineInquiry($msisdn);

        return $this->neutral($raw, fn () => ['valid_to' => $after->ok() ? $after->get('plan_valid_to') : null, 'subscriptions' => count($subs)]);
    }

    private static function subscriptionOf(array $purchase, array $balance): string
    {
        return (string) ($balance['subscription'] ?? $purchase['id'] ?? '');
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $map */
    private function neutral(SupplierResult $raw, callable $map): SupplierResult
    {
        $ok = $raw->outcome === Outcome::Success || $raw->outcome === Outcome::Warning;

        return new SupplierResult($raw->outcome, $raw->transactionId, $ok ? $map($raw->data) : [],
            $raw->warnings, $raw->errorCode, $raw->errorMessage);
    }

    /** The first non-empty value among these response keys. */
    private static function first(array $r, array $keys): ?string
    {
        foreach ($keys as $k) {
            $v = Client::text($r[$k] ?? '');
            if ($v !== '') {
                return $v;
            }
        }

        return null;
    }

    /** A repeated XML element as a list, whether PWG sent one or several. */
    private static function list(mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            return [];
        }

        return array_is_list($value) ? $value : [$value];
    }

    /** The element's text, or null when empty. "0" stays "0". */
    private static function orNull(mixed $value): ?string
    {
        $v = Client::text($value);

        return $v === '' ? null : $v;
    }

    private static function yes(mixed $value): ?bool
    {
        $v = strtoupper(Client::text($value));

        return $v === '' ? null : in_array($v, ['TRUE', 'Y', 'YES'], true);
    }
}
