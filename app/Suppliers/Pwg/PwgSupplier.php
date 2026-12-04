<?php

namespace App\Suppliers\Pwg;

use App\Suppliers\ActivationRequest;
use App\Suppliers\Address;
use App\Suppliers\NotConfirmedYet;
use App\Suppliers\Outcome;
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

            return [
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
     * Activate (PWG API doc 10/23/2023; fields as the dealer portal sends them: esn, planId, zip, state) with the plan's
     * billing code (decision 30). data: msisdn (when PWG returns it), iccid, status. Written; first tried on the test line.
     */
    public function activate(ActivationRequest $request): SupplierResult
    {
        $h = $request->holder ?? [];
        $raw = $this->client->change('Activate', array_filter([
            'esn' => $request->iccid, 'imei' => $request->imei, 'planId' => $request->planCode,
            'firstName' => $h['first_name'] ?? null, 'lastName' => $h['last_name'] ?? null,
            'address1' => $h['address1'] ?? null, 'address2' => $h['address2'] ?? null, 'city' => $h['city'] ?? null,
            'state' => $request->state, 'zip' => $request->zip,
            'BillingCode' => $request->billingCode,
        ], fn ($v) => $v !== null && $v !== ''));

        return $this->neutral($raw, fn (array $r) => [
            'msisdn' => self::first($r, ['MDN', 'mdn', 'MSISDN', 'msisdn']),
            'iccid' => self::first($r, ['SIM', 'sim', 'ESN', 'esn']) ?? $request->iccid,
            'status' => 'active',
        ]);
    }

    /** Purchase (mdn, planId): a new period of the plan. */
    public function purchasePlan(string $msisdn, string $planCode): SupplierResult
    {
        $raw = $this->client->change('Purchase', ['mdn' => $msisdn, 'planId' => $planCode]);

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'plan_code' => $planCode]);
    }

    /** ChangePlan (mdn, sim, newplanID), e.g. to plan 888 "SUSPEND Plan" and back (decision 33). */
    public function changePlan(string $msisdn, string $iccid, string $planCode): SupplierResult
    {
        $raw = $this->client->change('ChangePlan', ['mdn' => $msisdn, 'sim' => $iccid, 'newplanID' => $planCode]);

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'plan_code' => $planCode]);
    }

    /** ChangeBillingCode (mdn, BillingCode): PWG letter of Nov 2023. Field names to confirm on the test line. */
    public function changeBillingCode(string $msisdn, string $code): SupplierResult
    {
        $raw = $this->client->change('ChangeBillingCode', ['mdn' => $msisdn, 'BillingCode' => $code]);

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'billing_code' => $code]);
    }

    /** Hotline (mdn, hotlineNumber, hotlineChargeable): the number and Y/N from the carrier's settings. */
    public function suspend(string $msisdn): SupplierResult
    {
        $c = \App\Models\Carrier::where('code', 'pwg')->first();
        $number = preg_replace('/\D/', '', (string) $c?->setting('hotline_number'));
        if ($number === '') {
            throw new \RuntimeException('PWG: set the hotline number in Carriers → PWG → Settings first.');
        }

        $raw = $this->client->change('Hotline', ['mdn' => $msisdn, 'hotlineNumber' => $number, 'hotlineChargeable' => 'N']);

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'status' => 'hotlined']);
    }

    /** RemoveHotline (mdn). */
    public function restore(string $msisdn): SupplierResult
    {
        $raw = $this->client->change('RemoveHotline', ['mdn' => $msisdn]);

        return $this->neutral($raw, fn () => ['msisdn' => $msisdn, 'status' => 'active']);
    }

    public function deactivate(string $msisdn): SupplierResult
    {
        throw NotConfirmedYet::notBuilt('pwg', 'Disconnect');
    }

    public function updateE911(string $msisdn, Address $address): SupplierResult
    {
        throw NotConfirmedYet::notBuilt('pwg', 'UpdateE911Address');
    }

    public function adjustBalance(string $msisdn, string $iccid, string $unit, int $amount): SupplierResult
    {
        throw NotConfirmedYet::notBuilt('pwg', 'AdjustBalance');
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
