<?php

namespace App\Suppliers\ThreeTwoOne;

use App\Suppliers\ActivationRequest;
use App\Suppliers\Address;
use App\Suppliers\NotConfirmedYet;
use App\Suppliers\Outcome;
use App\Suppliers\Supplier;
use App\Suppliers\SupplierResult;

/**
 * 321 Communications (T-Mobile network) behind the Supplier interface.
 *
 * Only requests shown in 321's API document are sent (ActivateSubscriber, ActivateSubscriberWithAddress,
 * AdjustBalance). The others throw NotConfirmedYet until their request models are checked in 321's Swagger.
 */
class ThreeTwoOneSupplier implements Supplier
{
    private const UNITS = ['data_mb' => 'MBYTES', 'minutes' => 'MINUTES', 'messages' => 'MESSAGES'];

    public function __construct(private readonly Client $client) {}

    public function code(): string
    {
        return '321';
    }

    public function querySim(string $iccid): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'QuerySIM');
    }

    public function activate(ActivationRequest $request): SupplierResult
    {
        $body = [
            'sim' => $request->iccid,
            'zip' => $request->zip,
            'plan_soc' => $request->planCode,
            'imei' => $request->imei ?? '',
            'label' => $request->label ?? '',
        ];

        if ($request->e911 !== null) {
            $body += [
                'e911AddressStreet1' => $request->e911->street1,
                'e911AddressStreet2' => $request->e911->street2 ?? '',
                'e911AddressCity' => $request->e911->city,
                'e911AddressState' => $request->e911->state,
                'e911AddressZip' => $request->e911->zip,
            ];
        }

        $raw = $this->client->change($request->e911 ? 'ActivateSubscriberWithAddress' : 'ActivateSubscriber', $body);

        return $this->neutral($raw, [
            'msisdn' => $raw->get('msisdn'),
            'iccid' => $raw->get('iccid'),
            'account_id' => $raw->get('accountId'),
            'status' => $raw->get('status'),
        ]);
    }

    public function lineInquiry(string $msisdn): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'SubscriberInquiry');
    }

    public function purchasePlan(string $msisdn, string $planCode, ?Address $e911 = null): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'purchase plan');
    }

    public function changePlan(string $msisdn, string $iccid, string $planCode, ?Address $e911 = null): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'change plan');
    }

    public function changeBillingCode(string $msisdn, string $code): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'change billing code');
    }

    public function suspend(string $msisdn): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'SuspendSubscriber');
    }

    public function restore(string $msisdn): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'RestoreSubscriber');
    }

    public function deactivate(string $msisdn, ?string $iccid = null): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'DeActivateSubscriber');
    }

    public function swapSim(string $msisdn, string $oldIccid, string $newIccid): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'ChangeSIM');
    }

    public function changeNumber(string $msisdn, string $iccid, string $zip, ?string $imei = null): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'ChangeMDN');
    }

    public function reconnect(string $msisdn, string $iccid, string $planCode, string $zip, ?string $billingCode = null, ?\App\Suppliers\Address $e911 = null): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'ReactivateSubscriber');
    }

    public function queryHlr(string $msisdn, string $iccid): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'QueryNetwork');
    }

    public function adjustExpiry(string $msisdn, \DateTimeInterface $date, string $format = 'Y-m-d'): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'expiry date change');
    }

    public function esimProfile(string $iccid): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'eSIM profile');
    }

    public function queryUsage(string $msisdn): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'usage');
    }

    public function resetVoicemail(string $msisdn, string $iccid): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'ResetVMPassword');
    }

    public function voicemailLanguage(string $msisdn, string $iccid, string $language): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'voicemail language');
    }

    public function cancelDeviceLocation(string $msisdn, string $iccid): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'CancelDeviceLocation');
    }

    public function updateE911(string $msisdn, Address $address, ?string $iccid = null): SupplierResult
    {
        throw NotConfirmedYet::for('321', 'UpdateE911Address');
    }

    public function addWifiCalling(string $msisdn, string $iccid, Address $address): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'add Wi-Fi Calling');
    }

    public function removeWifiCalling(string $msisdn, string $iccid): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'remove Wi-Fi Calling');
    }

    public function queryDevice(string $imei): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'device check');
    }

    public function validatePort(string $msisdn, string $iccid): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'port-in check');
    }

    public function portIn(\App\Suppliers\PortRequest $request): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'port-in');
    }

    public function queryPortIn(string $msisdn): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'port-in status');
    }

    public function modifyPortIn(\App\Suppliers\PortRequest $request, ?string $orderId = null): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'port-in update');
    }

    public function cancelPortIn(string $msisdn, string $iccid): SupplierResult
    {
        throw \App\Suppliers\NotConfirmedYet::notBuilt('321', 'port-in cancel');
    }

    public function adjustBalance(string $msisdn, string $iccid, string $unit, int $amount): SupplierResult
    {
        $uom = self::UNITS[$unit] ?? throw new \InvalidArgumentException("Unknown unit {$unit}.");

        $body = ['msisdn' => $msisdn, 'iccid' => $iccid, 'uom' => $uom, 'bucketValue' => $amount];
        if ($uom === 'MBYTES') {
            $body['bucketForDataTopUp'] = 'A'; // A = additional data; B = base pack (not used yet)
        }

        $raw = $this->client->change('AdjustBalance', $body);

        return $this->neutral($raw, [
            'remaining' => $raw->get('remaining'),
            'adjustment' => $raw->get('adjustment'),
        ]);
    }

    /** Same outcome and IDs, neutral data keys only. */
    private function neutral(SupplierResult $raw, array $data): SupplierResult
    {
        return new SupplierResult(
            $raw->outcome,
            $raw->transactionId,
            $raw->outcome === Outcome::Failed || $raw->outcome === Outcome::Unknown ? [] : $data,
            $raw->warnings,
            $raw->errorCode,
            $raw->errorMessage,
        );
    }
}
