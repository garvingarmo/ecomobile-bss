<?php

namespace App\Suppliers;

final class ActivationRequest
{
    public function __construct(
        public readonly string $iccid,
        public readonly string $zip,
        public readonly string $planCode,   // the aggregator's plan code for this EcoMobile plan
        public readonly ?string $imei = null,
        public readonly ?string $label = null, // our own reference, e.g. the BSS line ID
        public readonly ?Address $e911 = null,
        public readonly ?string $billingCode = null,   // the carrier billing code the line starts on (PWG: decision 30)
        public readonly ?string $state = null,         // two-letter state of the ZIP, where the carrier asks for it
        public readonly ?array $holder = null,         // account holder: first_name, last_name, address1, address2, city, state, zip
    ) {}
}
