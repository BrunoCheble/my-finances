<?php

namespace App\Meters;

use Carbon\CarbonImmutable;

/** A billing period; both ends included (21/09 to 20/10 is 30 days). */
final class Period
{
    public readonly CarbonImmutable $from;

    public readonly CarbonImmutable $to;

    public function __construct(string $from, string $to)
    {
        $this->from = CarbonImmutable::parse($from)->startOfDay();
        $this->to = CarbonImmutable::parse($to)->startOfDay();
        if ($this->to->lt($this->from)) {
            throw new \InvalidArgumentException('A period cannot end before it starts');
        }
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }
}
