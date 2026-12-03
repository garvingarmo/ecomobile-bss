<?php

namespace App\Inventory;

use App\Models\Sim;

final class ReserveResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?Sim $sim = null,
        public readonly ?string $reservation = null, // token for markUsed / release / markCheck
        public readonly ?string $reason = null,      // not_found, not_available, pool_empty, busy
        public readonly ?SimStatus $status = null,   // the SIM's status when not available
    ) {}

    public static function reserved(Sim $sim, string $token): self
    {
        return new self(true, $sim, $token);
    }

    public static function refused(string $reason, ?SimStatus $status = null): self
    {
        return new self(false, reason: $reason, status: $status);
    }
}
