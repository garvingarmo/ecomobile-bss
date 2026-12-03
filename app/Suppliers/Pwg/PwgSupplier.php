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
     * The PUKs are fetched live for staff (owner, Dec 3 2026: a customer's PUK is looked up from the aggregator when needed)
     * and never stored: the call log masks them and inventory does not keep them. Never pass them to dealer-facing answers.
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

    public function activate(ActivationRequest $request): SupplierResult
    {
        throw NotConfirmedYet::notBuilt('pwg', 'Activate');
    }

    public function suspend(string $msisdn): SupplierResult
    {
        throw NotConfirmedYet::notBuilt('pwg', 'WirelessHotline');
    }

    public function restore(string $msisdn): SupplierResult
    {
        throw NotConfirmedYet::notBuilt('pwg', 'RemoveHotline');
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
