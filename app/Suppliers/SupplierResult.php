<?php

namespace App\Suppliers;

/**
 * The plain, aggregator-neutral answer every supplier operation returns.
 *
 * `data` holds neutral keys only (msisdn, iccid, status, ...), never an aggregator's own field names.
 */
final class SupplierResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly Outcome $outcome,
        public readonly string $transactionId,
        public readonly array $data = [],
        public readonly array $warnings = [],
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
    ) {}

    /** The operation took effect (with or without a warning). */
    public function ok(): bool
    {
        return $this->outcome === Outcome::Success || $this->outcome === Outcome::Warning;
    }

    public function unknown(): bool
    {
        return $this->outcome === Outcome::Unknown;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }
}
