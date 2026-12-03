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
