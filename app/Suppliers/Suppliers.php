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

    private function status(string $code): string
    {
        return (string) \App\Models\Carrier::where('code', $code)->value('status');
    }

    private function make(string $code): Supplier
    {
        $config = config("suppliers.{$code}") ?? throw new InvalidArgumentException("Unknown supplier {$code}.");

        if (($config['driver'] ?? 'fake') === 'fake') {
            // Fail closed (security standard, section 6): in production a carrier that sends requests (live or
            // sandbox) never answers from the fake adapter, which would fake activations and changes.
            if (app()->environment('production')
                && \App\Models\Carrier::where('code', $code)->whereIn('status', ['live', 'sandbox'])->exists()) {
                throw new \RuntimeException("Supplier {$code} is {$this->status($code)} but its driver is fake: set SUPPLIER_".strtoupper($code).'_DRIVER=live in .env.');
            }

            return new FakeSupplier($code);
        }

        return match ($code) {
            '321' => new ThreeTwoOneSupplier(new ThreeTwoOneClient($config)),
            'pwg' => new PwgSupplier(new PwgClient($config)),
            default => throw new InvalidArgumentException("No live adapter for {$code}."),
        };
    }
}
