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
    public function purchasePlan(string $msisdn, string $planCode): SupplierResult;

    /** Move the line to another of the carrier's plans (upgrade, downgrade, suspend plan). data: msisdn, plan_code. */
    public function changePlan(string $msisdn, string $iccid, string $planCode): SupplierResult;

    /** Move the line to another billing code (wholesale rate). data: msisdn, billing_code. */
    public function changeBillingCode(string $msisdn, string $code): SupplierResult;

    /** Hotline the line (calls go to the hotline number only). */
    public function suspend(string $msisdn): SupplierResult;

    public function restore(string $msisdn): SupplierResult;

    public function deactivate(string $msisdn): SupplierResult;

    public function updateE911(string $msisdn, Address $address): SupplierResult;

    /**
     * Add (positive) or remove (negative) units. $unit: data_mb, minutes, messages.
     * data: remaining, adjustment.
     */
    public function adjustBalance(string $msisdn, string $iccid, string $unit, int $amount): SupplierResult;
}
