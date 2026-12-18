<?php

namespace App\Meters;

/**
 * A utility bill built line by line, the way Portuguese suppliers print it:
 * each line is rounded to cents, VAT is computed per VAT group on the rounded base.
 */
final class Bill
{
    /** @var BillLine[] */
    public array $lines = [];

    /** True when some part was priced with an assumption (e.g. a water tier not in the tariff). */
    public bool $approximate = false;

    /**
     * @param array<string, float> $vatRates VAT group => rate (e.g. ['6' => 0.06, '23' => 0.23])
     */
    public function __construct(private array $vatRates)
    {
    }

    public function add(string $section, string $description, float $quantity, float $unitPrice, string $vatGroup): BillLine
    {
        return $this->addAmount($section, $description, $quantity, $unitPrice, self::cents($quantity * $unitPrice), $vatGroup);
    }

    public function addAmount(string $section, string $description, float $quantity, float $unitPrice, float $amount, string $vatGroup): BillLine
    {
        if (! array_key_exists($vatGroup, $this->vatRates)) {
            throw new \InvalidArgumentException("Unknown VAT group {$vatGroup}");
        }

        return $this->lines[] = new BillLine($section, $description, $quantity, $unitPrice, self::cents($amount), $vatGroup);
    }

    /**
     * @return array<string, array{rate: float, base: float, vat: float}>
     */
    public function vat(): array
    {
        $groups = [];
        foreach ($this->lines as $line) {
            $groups[$line->vatGroup] = ($groups[$line->vatGroup] ?? 0) + $line->amount;
        }

        $result = [];
        foreach ($groups as $group => $base) {
            $base = self::cents($base);
            $rate = $this->vatRates[$group];
            $result[$group] = ['rate' => $rate, 'base' => $base, 'vat' => self::cents($base * $rate)];
        }

        return $result;
    }

    public function subtotal(): float
    {
        return self::cents(array_sum(array_map(fn (BillLine $l) => $l->amount, $this->lines)));
    }

    public function vatTotal(): float
    {
        return self::cents(array_sum(array_column($this->vat(), 'vat')));
    }

    public function total(): float
    {
        return self::cents($this->subtotal() + $this->vatTotal());
    }

    /** Sum of the lines of one section (before VAT). */
    public function section(string $section): float
    {
        return self::cents(array_sum(array_map(
            fn (BillLine $l) => $l->section === $section ? $l->amount : 0,
            $this->lines,
        )));
    }

    public static function cents(float $value): float
    {
        return round($value, 2);
    }
}
