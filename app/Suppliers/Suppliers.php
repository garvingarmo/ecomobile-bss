<?php

namespace App\Suppliers;

use App\Suppliers\Fake\FakeSupplier;
use App\Suppliers\Pwg\Client as PwgClient;
use App\Suppliers\Pwg\PwgSupplier;
use App\Suppliers\ThreeTwoOne\Client as ThreeTwoOneClient;
use App\Suppliers\ThreeTwoOne\ThreeTwoOneSupplier;
use InvalidArgumentException;

/**
 * Gives the adapter for an aggregator code ("321", later "pwg", "bc"), live or fake per config/suppliers.php.
 */
class Suppliers
{
    /** @var array<string, Supplier> */
    private array $made = [];

    public function get(string $code): Supplier
    {
        return $this->made[$code] ??= $this->make($code);
    }

    private function make(string $code): Supplier
    {
        $config = config("suppliers.{$code}") ?? throw new InvalidArgumentException("Unknown supplier {$code}.");

        if (($config['driver'] ?? 'fake') === 'fake') {
            return new FakeSupplier($code);
        }

        return match ($code) {
            '321' => new ThreeTwoOneSupplier(new ThreeTwoOneClient($config)),
            'pwg' => new PwgSupplier(new PwgClient($config)),
            default => throw new InvalidArgumentException("No live adapter for {$code}."),
        };
    }
}
