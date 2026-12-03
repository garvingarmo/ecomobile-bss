<?php

namespace App\Suppliers;

use LogicException;

/**
 * Thrown by a live adapter for an operation whose request body is not yet confirmed from the aggregator's
 * specification. Better to stop than to send a guessed request to a live network.
 */
final class NotConfirmedYet extends LogicException
{
    public static function for(string $supplier, string $operation): self
    {
        return new self("{$supplier}: the request for {$operation} is not confirmed yet (check the API specification).");
    }

    public static function notBuilt(string $supplier, string $operation): self
    {
        return new self("{$supplier}: {$operation} is not built yet.");
    }
}
