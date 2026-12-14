<?php

namespace App\Suppliers;

final class Address
{
    public function __construct(
        public readonly string $street1,
        public readonly ?string $street2,
        public readonly string $city,
        public readonly string $state,
        public readonly string $zip,
    ) {}

    /** "1 Main St, Apt 2, Miami, FL 33101" */
    public function oneLine(): string
    {
        return implode(', ', array_filter([$this->street1, $this->street2, $this->city, trim($this->state.' '.$this->zip)]));
    }
}
