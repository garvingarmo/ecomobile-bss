<?php

namespace App\Billing;

use RuntimeException;

final class InsufficientFunds extends RuntimeException
{
    public function __construct(public readonly int $balance, public readonly int $needed)
    {
        parent::__construct('Not enough in the account wallet: $'.number_format($balance / 100, 2).' for $'.number_format($needed / 100, 2).'.');
    }
}
