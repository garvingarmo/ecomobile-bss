<?php

namespace App\Suppliers;

/**
 * A number brought from another carrier (port-in): the line's activation details plus what the old carrier needs to
 * release the number. The account number and PIN are the customer's at the old carrier (never shown again, kept
 * encrypted only while the port is open).
 */
final class PortRequest
{
    public function __construct(
        public readonly ActivationRequest $line,
        public readonly string $msisdn,          // the number to bring, 10 digits
        public readonly string $accountNumber,   // account number at the old carrier
        public readonly string $pin,             // PIN / passcode / port-out PIN at the old carrier
        public readonly string $firstName,       // account holder at the old carrier
        public readonly string $lastName,
        public readonly Address $billing,        // billing address on the old account
        public readonly string $authorizedBy,    // who authorizes the port (first and last name)
    ) {}

    /** "123 N Main St" → [number, name, direction]; the carrier wants the street number apart. */
    public function street(): array
    {
        $s = trim($this->billing->street1);
        if (preg_match('/^(\S*\d\S*)\s+(.+)$/', $s, $m)) {
            return [$m[1], $m[2], ''];
        }

        return ['', $s, ''];
    }
}
