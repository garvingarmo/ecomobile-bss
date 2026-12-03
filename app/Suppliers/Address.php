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
}
