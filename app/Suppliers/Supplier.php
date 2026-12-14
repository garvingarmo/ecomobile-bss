<?php

namespace App\Suppliers;

/**
 * What every aggregator adapter provides (321 first; PWG and BlueConnects later).
 *
 * Operations grow as modules are built. Each returns a SupplierResult with neutral keys.
 */
interface Supplier
{
    /** Short code used in the database and settings, e.g. "321". Never shown to dealers or customers. */
    public function code(): string;

    /** SIM status. data: iccid, status. */
    public function querySim(string $iccid): SupplierResult;

    /** New line. data: msisdn, iccid, account_id, status. */
    public function activate(ActivationRequest $request): SupplierResult;

    /** data: msisdn, status, plan_code. */
    public function lineInquiry(string $msisdn): SupplierResult;

    /** Buy / renew the plan on the line (a new plan period). data: msisdn, plan_code. */
    public function purchasePlan(string $msisdn, string $planCode, ?Address $e911 = null): SupplierResult;

    /** Move the line to another of the carrier's plans (upgrade, downgrade, suspend plan). data: msisdn, plan_code. */
    public function changePlan(string $msisdn, string $iccid, string $planCode, ?Address $e911 = null): SupplierResult;

    /** Move the line to another billing code (wholesale rate). data: msisdn, billing_code. */
    public function changeBillingCode(string $msisdn, string $code): SupplierResult;

    /** Hotline the line (calls go to the hotline number only). */
    public function suspend(string $msisdn): SupplierResult;

    public function restore(string $msisdn): SupplierResult;

    public function deactivate(string $msisdn, ?string $iccid = null): SupplierResult;

    public function updateE911(string $msisdn, Address $address, ?string $iccid = null): SupplierResult;

    /** Add Wi-Fi Calling with its E911 address (where the carrier does not add it with the plan). */
    public function addWifiCalling(string $msisdn, string $iccid, Address $address): SupplierResult;

    /** Remove Wi-Fi Calling. */
    public function removeWifiCalling(string $msisdn, string $iccid): SupplierResult;

    /**
     * Device (IMEI) check, read-only. data: supported (bool), esim (bool), wifi_calling (bool), volte (bool), make, model,
     * technology, reason (why not supported).
     */
    public function queryDevice(string $imei): SupplierResult;

    /** Port-in eligibility (read-only). data: eligible (bool), description. */
    public function validatePort(string $msisdn, string $iccid): SupplierResult;

    /** Port-in: activate the SIM with the customer's number from another carrier. data: msisdn, iccid, status (porting). */
    public function portIn(PortRequest $request): SupplierResult;

    /** Port-in status. data: status (pending, resolution_required, completed, cancelled, unknown), description. */
    public function queryPortIn(string $msisdn): SupplierResult;

    /** Correct the details of a port-in in progress (account, PIN, name, address). */
    public function modifyPortIn(PortRequest $request, ?string $orderId = null): SupplierResult;

    public function cancelPortIn(string $msisdn, string $iccid): SupplierResult;

    /**
     * Add (positive) or remove (negative) units. $unit: data_mb, minutes, messages.
     * data: remaining, adjustment.
     */
    public function adjustBalance(string $msisdn, string $iccid, string $unit, int $amount): SupplierResult;

    // Line changes (owner, Dec 14 2026: PWG line functions for lines the BSS runs)

    /** A new SIM or eSIM on the line; the number stays. data: msisdn, iccid. */
    public function swapSim(string $msisdn, string $oldIccid, string $newIccid): SupplierResult;

    /** A new number for the line, in the ZIP's area. data: msisdn (the new number). */
    public function changeNumber(string $msisdn, string $iccid, string $zip, ?string $imei = null): SupplierResult;

    /** Reconnects a disconnected line with a plan (and its billing code). data: msisdn, iccid. */
    public function reconnect(string $msisdn, string $iccid, string $planCode, string $zip, ?string $billingCode = null, ?Address $e911 = null): SupplierResult;

    /** What the network holds for the line (read-only). data: msisdn, iccid, imei, imsi, sim_status, features. */
    public function queryHlr(string $msisdn, string $iccid): SupplierResult;

    public function resetVoicemail(string $msisdn, string $iccid): SupplierResult;

    /**
     * A new expiry date for the running plan ($format: how the carrier wants the date, e.g. Y-m-d or m-d-Y). The answer
     * is read back: data valid_to (the carrier's date after the change, when known).
     */
    public function adjustExpiry(string $msisdn, \DateTimeInterface $date, string $format = 'Y-m-d'): SupplierResult;

    /**
     * The eSIM profile of a SIM (read-only): data esim (bool), activation_code (the QR content, LPA:1$...),
     * matching_id, state. A physical SIM: refused, or esim false.
     */
    public function esimProfile(string $iccid): SupplierResult;

    /** The data allowance at the network (read-only). data: account_status, soc, type, limit, used, usage_status. */
    public function queryUsage(string $msisdn): SupplierResult;

    /** $language: en or es. */
    public function voicemailLanguage(string $msisdn, string $iccid, string $language): SupplierResult;

    /** Network reset: the phone registers again (the customer restarts it). */
    public function cancelDeviceLocation(string $msisdn, string $iccid): SupplierResult;
}
