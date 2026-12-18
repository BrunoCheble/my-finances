<?php

namespace App\Meters;

final class BillLine
{
    public function __construct(
        public readonly string $section,
        public readonly string $description,
        public readonly float $quantity,
        public readonly float $unitPrice,
        public readonly float $amount,
        public readonly string $vatGroup,
    ) {
    }
}
