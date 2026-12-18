<?php

namespace App\Meters\Invoices;

/** What a utility invoice says about the meter: the period, the readings that closed it and the total. */
final class ParsedMeterInvoice
{
    /**
     * @param array<string, float>|null $registers electricity registers at the end reading (cheias, ponta, vazio)
     */
    public function __construct(
        public readonly string $service,
        public readonly string $document,
        public readonly string $periodStart,
        public readonly string $periodEnd,
        public readonly string $readFrom,
        public readonly string $readOn,
        public readonly float $startValue,
        public readonly float $endValue,
        public readonly float $total,
        public readonly bool $estimated,
        public readonly ?array $registers = null,
        public readonly ?float $conversionFactor = null,
        public readonly ?string $dueDate = null,
        /** key of the supplier (config/meters.php 'supplier_key') */
        public readonly string $supplier = '',
    ) {
    }

    /** Consumption in meter units (kWh, m³) between the two readings. */
    public function consumption(): float
    {
        return round($this->endValue - $this->startValue, 3);
    }

    /** Days between the two readings (at least 1). */
    public function days(): int
    {
        return max(1, (int) \Carbon\CarbonImmutable::parse($this->readFrom)->diffInDays(\Carbon\CarbonImmutable::parse($this->readOn)));
    }
}
