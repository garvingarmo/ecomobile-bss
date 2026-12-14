<?php

namespace App\Suppliers\Fake;

use App\Suppliers\ActivationRequest;
use App\Suppliers\Address;
use App\Suppliers\Outcome;
use App\Suppliers\PortRequest;
use App\Suppliers\Supplier;
use App\Suppliers\SupplierResult;
use Illuminate\Support\Str;

/**
 * Answers like an aggregator without calling one: for development, tests and demos before test credentials exist.
 *
 * Special values to try the unhappy paths:
 * - an ICCID ending in 0000 is refused; one ending in 9999 gives no answer (Outcome::Unknown);
 * - plan code "WARN" succeeds with a warning.
 */
class FakeSupplier implements Supplier
{
    public function __construct(private readonly string $code = '321') {}

    public function code(): string
    {
        return $this->code;
    }

    /** Test switches: activations with no answer (by SIM), SIM status per SIM (INUSE, AVAILABLE), plan changes refused. */
    public static array $noAnswer = [];

    public static array $simStatus = [];

    public static bool $refusePlans = false;

    public static function reset(): void
    {
        self::$noAnswer = [];
        self::$simStatus = [];
        self::$refusePlans = false;
        self::$portStatus = [];
    }

    public function querySim(string $iccid): SupplierResult
    {
        if (isset(self::$simStatus[$iccid])) {
            $inUse = strtoupper(self::$simStatus[$iccid]) === 'INUSE';

            return $this->ok(['iccid' => $iccid, 'status' => strtolower(self::$simStatus[$iccid]), 'activation_eligible' => ! $inUse]);
        }

        return match (true) {
            str_ends_with($iccid, '0000') => $this->failed('SIM_NOT_FOUND', 'SIM not found.'),
            str_ends_with($iccid, '9999') => $this->unknown(),
            default => $this->ok(['iccid' => $iccid, 'status' => 'available']),
        };
    }

    public function activate(ActivationRequest $request): SupplierResult
    {
        if (in_array($request->iccid, self::$noAnswer, true)) {
            return $this->unknown();
        }
        if (str_ends_with($request->iccid, '0000')) {
            return $this->failed('SIM_NOT_AVAILABLE', 'SIM cannot be activated.');
        }
        if (str_ends_with($request->iccid, '9999')) {
            return $this->unknown();
        }

        $data = [
            'msisdn' => '555'.substr(str_pad(preg_replace('/\D/', '', $request->iccid), 7, '0', STR_PAD_LEFT), -7),
            'iccid' => $request->iccid,
            'account_id' => 'FAKE-'.substr(md5($request->iccid), 0, 8),
            'status' => 'active',
        ];

        return $request->planCode === 'WARN'
            ? new SupplierResult(Outcome::Warning, $this->tx(), $data, ['GENS-0420'])
            : $this->ok($data);
    }

    public function lineInquiry(string $msisdn): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'status' => 'active', 'plan_code' => 'FAKEPLAN']);
    }

    /** A plan code ending in FAIL is refused; one ending in NOANSWER gets no answer. */
    public function purchasePlan(string $msisdn, string $planCode, ?Address $e911 = null): SupplierResult
    {
        if (self::$refusePlans) {
            return $this->failed('REFUSED', 'Plan refused (test).');
        }

        return $this->byCode($planCode, ['msisdn' => $msisdn, 'plan_code' => $planCode]);
    }

    public function changePlan(string $msisdn, string $iccid, string $planCode, ?Address $e911 = null): SupplierResult
    {
        if (self::$refusePlans) {
            return $this->failed('REFUSED', 'Plan refused (test).');
        }

        return $this->byCode($planCode, ['msisdn' => $msisdn, 'plan_code' => $planCode]);
    }

    public function changeBillingCode(string $msisdn, string $code): SupplierResult
    {
        return $this->byCode($code, ['msisdn' => $msisdn, 'billing_code' => $code]);
    }

    private function byCode(string $code, array $data): SupplierResult
    {
        return match (true) {
            str_ends_with($code, 'FAIL') => $this->failed('REFUSED', 'Refused.'),
            str_ends_with($code, 'NOANSWER') => $this->unknown(),
            default => $this->ok($data),
        };
    }

    public function suspend(string $msisdn): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'status' => 'suspended']);
    }

    public function restore(string $msisdn): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'status' => 'active']);
    }

    public function deactivate(string $msisdn, ?string $iccid = null): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'status' => 'deactivated']);
    }

    public function swapSim(string $msisdn, string $oldIccid, string $newIccid): SupplierResult
    {
        return str_ends_with($newIccid, '0000') ? new SupplierResult(Outcome::Failed, (string) Str::uuid(), errorCode: 'SIM', errorMessage: 'SIM NOT AVAILABLE')
            : $this->ok(['msisdn' => $msisdn, 'iccid' => $newIccid]);
    }

    public function changeNumber(string $msisdn, string $iccid, string $zip, ?string $imei = null): SupplierResult
    {
        return $this->ok(['msisdn' => substr($zip, 0, 3).'555'.substr($msisdn, -4)]);
    }

    public function reconnect(string $msisdn, string $iccid, string $planCode, string $zip, ?string $billingCode = null, ?Address $e911 = null): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'iccid' => $iccid, 'status' => 'active']);
    }

    public function queryHlr(string $msisdn, string $iccid): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'iccid' => $iccid, 'imei' => '356000000000101', 'imsi' => '310260000000101', 'sim_status' => 'INUSE', 'features' => ['CAMEL', 'VM']]);
    }

    public function adjustExpiry(string $msisdn, \DateTimeInterface $date, string $format = 'Y-m-d'): SupplierResult
    {
        // like PWG when the format is wrong: a day over 12 in the month's place is refused
        return $format === 'd-m-Y' ? $this->failed('DATE', 'Invalid expiry date') : $this->ok(['valid_to' => $date->format('Y-m-d').' 02:52:14']);
    }

    /** ICCIDs ending 1001 or 1236 are physical SIMs (refused, as PWG does); others are eSIMs. */
    public function esimProfile(string $iccid): SupplierResult
    {
        if (str_ends_with($iccid, '1001') || str_ends_with($iccid, '1236')) {
            return $this->failed('ESIM', 'No eSIM profile found for this ICCID');
        }
        if (str_ends_with($iccid, '8614')) {   // as PWG for an eSIM already on a phone
            return $this->failed('8011', 'eSIM Profile already completed and mapped.');
        }

        return $this->ok(['esim' => true, 'activation_code' => 'LPA:1$smdp.example.test$K2-'.substr($iccid, -6), 'matching_id' => 'K2-'.substr($iccid, -6), 'state' => 'RELEASED']);
    }

    public function queryUsage(string $msisdn): SupplierResult
    {
        return $this->ok(['account_status' => 'ACTIVE', 'soc' => 'WHOADJTH2', 'type' => 'HOME', 'limit' => '1 GB', 'used' => '0 B', 'usage_status' => 'ACTIVE']);
    }

    public function resetVoicemail(string $msisdn, string $iccid): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn]);
    }

    public function voicemailLanguage(string $msisdn, string $iccid, string $language): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'language' => $language]);
    }

    public function cancelDeviceLocation(string $msisdn, string $iccid): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn]);
    }

    public function updateE911(string $msisdn, Address $address, ?string $iccid = null): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn]);
    }

    public function addWifiCalling(string $msisdn, string $iccid, Address $address): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'wifi_calling' => true]);
    }

    public function removeWifiCalling(string $msisdn, string $iccid): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'wifi_calling' => false]);
    }

    /** IMEIs ending 0000: not supported on the network; 1111: supported, no eSIM. */
    public function queryDevice(string $imei): SupplierResult
    {
        if (str_ends_with($imei, '0000')) {
            return $this->ok(['supported' => false, 'esim' => false, 'wifi_calling' => false, 'volte' => false, 'make' => 'TEST', 'model' => 'OLD PHONE',
                'technology' => '3G', 'reason' => 'This phone does not work on the network (3G only).']);
        }

        return $this->ok(['supported' => true, 'esim' => ! str_ends_with($imei, '1111'), 'wifi_calling' => true, 'volte' => true,
            'make' => 'APPLE', 'model' => 'IPHONE 13', 'technology' => '5G', 'reason' => null,
            'details' => ['NAME' => 'APPLE IPHONE 13 (A2482)', 'COMPATIBILITY' => 'VOICE DEVICE FULLY COMPATIBLE', 'NETWORKTECHNOLOGY' => '5G', 'TMOBILEAPPROVED' => 'YES',
                'VOLTECOMPATIBLE' => 'YES', 'VOLTEEMERGENCYCALLING' => 'YES', 'WIFICOMPATIBLE' => 'YES', 'ESIM' => 'AVAILABLE', 'VONRCOMPATIBLE' => 'NO',
                'SIMSIZE' => 'NANO', 'OSNAME' => 'IOS', 'YEARRELEASED' => '2021', 'BANDS' => 'LTE FDD BAND 2,LTE FDD BAND 4,LTE FDD BAND 12,NR BAND N41,NR BAND N71']]);
    }

    /** Numbers ending 0000: not eligible; 9999: no answer. */
    public function validatePort(string $msisdn, string $iccid): SupplierResult
    {
        return match (true) {
            str_ends_with($msisdn, '0000') => $this->failed('NOT_ELIGIBLE', 'Not eligible: number not found with the old carrier.'),
            str_ends_with($msisdn, '9999') => $this->unknown(),
            default => $this->ok(['eligible' => true, 'description' => 'Eligible. Inter-carrier request for '.$msisdn]),
        };
    }

    public function portIn(PortRequest $request): SupplierResult
    {
        if ($request->pin === '0000') {
            return $this->failed('PORT_REFUSED', 'Port-in refused: wrong PIN.');
        }

        return $this->ok(['msisdn' => $request->msisdn, 'iccid' => $request->line->iccid, 'status' => 'porting', 'description' => 'INTER']);
    }

    /** Test status per number, set with FakeSupplier::$portStatus[msisdn]; default pending. */
    public static array $portStatus = [];

    public function queryPortIn(string $msisdn): SupplierResult
    {
        $s = self::$portStatus[$msisdn] ?? 'PENDING';

        return $s === 'NOANSWER' ? $this->unknown() : $this->ok(['status' => \App\Suppliers\Pwg\PwgSupplier::portStatus($s), 'description' => $s]);
    }

    public function modifyPortIn(PortRequest $request, ?string $orderId = null): SupplierResult
    {
        return $this->ok(['msisdn' => $request->msisdn, 'description' => 'UPDATED. PORTIN IN PROGRESS']);
    }

    public function cancelPortIn(string $msisdn, string $iccid): SupplierResult
    {
        return $this->ok(['msisdn' => $msisdn, 'description' => 'PortIn request cancelled successfully']);
    }

    public function adjustBalance(string $msisdn, string $iccid, string $unit, int $amount): SupplierResult
    {
        return $this->ok(['remaining' => max(0, 1000 + $amount), 'adjustment' => $amount]);
    }

    private function ok(array $data): SupplierResult
    {
        return new SupplierResult(Outcome::Success, $this->tx(), $data);
    }

    private function failed(string $code, string $message): SupplierResult
    {
        return new SupplierResult(Outcome::Failed, $this->tx(), errorCode: $code, errorMessage: $message);
    }

    private function unknown(): SupplierResult
    {
        return new SupplierResult(Outcome::Unknown, $this->tx(), errorCode: 'NO_ANSWER', errorMessage: 'No answer.');
    }

    private function tx(): string
    {
        return 'fake-'.Str::uuid();
    }
}
