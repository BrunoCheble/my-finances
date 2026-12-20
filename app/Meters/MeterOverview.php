<?php

namespace App\Meters;

use App\Models\MeterInvoice;
use App\Models\MeterReading;
use Carbon\CarbonImmutable;

/**
 * What a meter costs so far, priced with the invoice rules.
 *
 * Start point: the most recent of (imported invoice, reading marked as "invoice"); nothing before an import.
 * With a reading after it, the consumption is real; without one, it is estimated from the consumption
 * per day of the last invoice, up to today. The next bill is projected at the same consumption per day.
 */
final class MeterOverview
{
    /** "Above the usual": the pace per day at least this much above the last invoice's. */
    public const ABOVE_USUAL = 0.2;

    public function __construct(private readonly ?CarbonImmutable $today = null)
    {
    }

    /**
     * What this meter debits in a month (Y-m): the imported invoice when its debit falls in it, else the
     * forecast of the invoice being filled in when its debit falls in it, else 0 (nothing debited that month).
     * Null without an imported invoice: nothing to go by.
     */
    public function debitIn(int $userId, string $service, string $month): ?float
    {
        $m = $this->forService($userId, $service);
        if (! $m['invoice']) {
            return null;
        }
        if ($m['invoice']->due_on?->format('Y-m') === $month) {
            return (float) $m['invoice']->total;
        }
        if ($m['projection'] && $m['projection']['due']->format('Y-m') === $month) {
            return $m['projection']['bill']->total();
        }

        return 0.0;
    }

    public function forService(int $userId, string $service): array
    {
        $config = config("meters.{$service}");
        $today = $this->today ?? CarbonImmutable::today();
        $readings = MeterReading::where('user_id', $userId)->where('service', $service)
            ->orderBy('read_at')->orderBy('id')->get();
        $invoice = MeterInvoice::where('user_id', $userId)->where('service', $service)
            ->orderByDesc('read_on')->orderByDesc('id')->first();

        // each user starts from their own imported invoice (or a reading marked as an invoice reading)
        $start = $this->startPoint($readings, $invoice);
        $latest = $start ? $readings->filter(fn (MeterReading $r) => $r->read_at->toDateString() > $start['date'])->last() : null;
        $perDay = $invoice ? $invoice->perDay() : 0.0;
        $factor = $invoice?->conversion_factor ?: $config['conversion_factor'] ?? null;

        $result = [
            'service' => $service,
            'supplier' => $config['supplier'],
            'unit' => $config['unit'],
            'start' => $start,
            'invoice' => $invoice,
            'per_day' => $perDay,
            'latest' => $latest ? ['date' => $latest->read_at->toDateString(), 'at' => $latest->read_at, 'value' => $latest->value, 'registers' => $latest->registers] : null,
            'reading_window' => $this->readingWindow($config['reading_window']),
            'readings' => $readings->sortByDesc(fn ($r) => $r->read_at->format('Y-m-d H:i:s') . sprintf('%010d', $r->id))->take(8)->values(),
            'estimated' => false,
            'consumption' => null,
            'days' => null,
            'so_far' => null,
            'projection' => null,
            'limit' => null,
            'billed_ahead' => null,
            'pace' => null,
        ];

        if (! $start) {
            return $result;
        }
        $from = CarbonImmutable::parse($start['date'])->addDay();
        if ($latest) {
            $to = $latest->read_at->toImmutable()->startOfDay();
            $consumption = max(0, round($latest->value - $start['value'], 3));
        } elseif ($perDay > 0 && $today->gte($from)) {
            // no reading yet: the same consumption per day as the last invoice, up to today
            $to = $today;
            $consumption = round($perDay * ((int) $from->diffInDays($today) + 1), 3);
            $result['estimated'] = true;
        } else {
            return $result;
        }

        $period = new Period($from->toDateString(), $to->toDateString());
        $result['consumption'] = $consumption;
        $result['days'] = $period->days();
        $result['so_far'] = $this->bill($service, $period, $consumption, $config, $factor);

        // the invoice being filled in: it closes on the same day of the month as the last one
        $cycleEnd = CarbonImmutable::parse($start['date'])->addMonthsNoOverflow($config['cycle_months']);
        $cycle = new Period($from->toDateString(), $cycleEnd->toDateString());
        $rate = $latest ? $consumption / $period->days() : $perDay;
        $projected = round($rate * $cycle->days(), 3);
        if ($latest && ($start['estimated'] ?? false) && $invoice) {
            // the last invoice ended on the supplier's estimate: the pace comes from the invoice's first reading
            // up to the real reading, and the meter may still be below what was already billed (paid in advance)
            $sinceStart = (int) $invoice->read_from->diffInDays($to);
            $used = $latest->value - (float) $invoice->start_value;
            if ($sinceStart > 0 && $used >= 0) {
                $rate = $used / $sinceStart;
                $daysLeft = max(0, $cycle->days() - $period->days());
                $projected = max(0, round($latest->value + $rate * $daysLeft - $start['value'], 3));
            }
            $result['billed_ahead'] = $latest->value < $start['value'] ? round($start['value'] - $latest->value, 3) : null;
        }
        // paid by direct debit some days after the period ends, like the last invoice
        $debitAfter = $invoice?->due_on ? (int) $invoice->period_end->diffInDays($invoice->due_on) : $config['debit_after_days'];
        $result['projection'] = [
            'consumption' => $projected,
            'period' => $cycle,
            'bill' => $this->bill($service, $cycle, $projected, $config, $factor),
            'due' => $cycle->to->addDays($debitAfter),
            // how far into that invoice we are today
            'day' => max(0, min($cycle->days(), (int) $from->diffInDays($this->today ?? CarbonImmutable::today()) + 1)),
        ];
        $result['limit'] = $this->limit($service, $cycle, $projected, self::tariffOn($config['versions'], $cycle->to->toDateString()));
        // the pace of this invoice against the last one, from a real reading only
        if ($latest && $invoice && $perDay > 0) {
            $pace = $projected / $cycle->days();
            $ratio = $pace / $perDay - 1;
            $result['pace'] = ['per_day' => round($pace, 3), 'usual' => round($perDay, 3), 'ratio' => round($ratio, 3), 'above' => $ratio >= self::ABOVE_USUAL];
        }
        if ($result['limit']) {
            // what is still left before the limit, to spread over the days the invoice still has
            $left = round($result['limit']['limit'] - $consumption, 3);
            $daysLeft = max(0, $cycle->days() - $period->days());
            $result['limit']['left'] = $left > 0 ? $left : null; // null: the limit was already reached
            $result['limit']['days_left'] = $daysLeft;
            $result['limit']['left_per_day'] = $left > 0 && $daysLeft > 0 ? round($left / $daysLeft, 3) : null;
            $result['limit']['until'] = $cycle->to;
            // the invoice if the consumption ends exactly at the limit
            $result['limit']['bill_at_limit'] = $this->bill($service, $cycle, $result['limit']['limit'], $config, $factor)->total();
        }

        return $result;
    }

    /**
     * The price threshold the forecast is heading to ("red zone"), or null when the service has none:
     * electricity: reduced VAT (6%) up to 200 kWh per 30 days, 23% above it;
     * water: the 3rd tier (above 15 m³ per 30 days) costs about twice the 2nd.
     *
     * @return array{label: string, limit: float, used: float, over: float, extra: float, status: string}|null
     */
    private function limit(string $service, Period $cycle, float $projected, array $tariff): ?array
    {
        $days = $cycle->days();
        if ($service === 'electricity') {
            $limit = $tariff['reduced_vat_kwh_per_30_days'] * $days / 30;
            $over = max(0, $projected - $limit);
            $price = $tariff['energy_kwh']['commercial'] + $tariff['energy_kwh']['access'];
            $extra = $over * $price * (0.23 - 0.06);
            $label = 'reduced VAT';
        } elseif ($service === 'water' && count($tariff['tiers']) >= 2) {
            $limit = round($tariff['tiers'][1] * $days / 30, 3); // end of the 2nd tier
            $over = max(0, $projected - $limit);
            $step = ($tariff['water_m3'][2] - $tariff['water_m3'][1]) + ($tariff['sanitation_m3'][2] - $tariff['sanitation_m3'][1]);
            $extra = $over * $step * 1.06;
            $label = '3rd tier';
        } else {
            return null;
        }

        $status = $over > 0 ? 'over' : ($projected >= $limit * 0.85 ? 'near' : 'ok');

        return ['label' => $label, 'limit' => round($limit, 3), 'used' => $projected, 'over' => round($over, 3), 'extra' => Bill::cents($extra), 'status' => $status];
    }

    private function bill(string $service, Period $period, float $consumption, array $config, ?float $factor): Bill
    {
        $tariff = self::tariffOn($config['versions'], $period->to->toDateString());

        return match ($service) {
            'electricity' => (new ElectricityCalculator())->bill($period, $consumption, $tariff),
            'gas' => (new GasCalculator())->bill($period, GasCalculator::kwhFromCubicMeters($consumption, $factor), $tariff),
            'water' => (new WaterCalculator())->bill($period, $consumption, $tariff),
        };
    }

    /** Latest price version that already applies on the given day. */
    public static function tariffOn(array $versions, string $date): array
    {
        $valid = array_filter($versions, fn ($v) => $v['from'] <= $date);

        return $valid ? end($valid) : $versions[0];
    }

    private function startPoint($readings, ?MeterInvoice $invoice): ?array
    {
        $candidates = [];
        if ($invoice) {
            $candidates[] = ['date' => $invoice->read_on->toDateString(), 'value' => $invoice->end_value, 'estimated' => $invoice->estimated, 'source' => 'import'];
        }
        $marked = $readings->where('invoice', true)->last();
        if ($marked) {
            $candidates[] = ['date' => $marked->read_at->toDateString(), 'value' => $marked->value, 'estimated' => false, 'source' => 'reading'];
        }
        // the most recent wins; on the same day, a reading of the user beats an invoice
        usort($candidates, fn ($a, $b) => [$a['date'], $a['source'] === 'reading'] <=> [$b['date'], $b['source'] === 'reading']);

        return $candidates ? end($candidates) : null;
    }

    /** Days to send the reading to the supplier, and whether it is now. */
    private function readingWindow(array $days): array
    {
        $today = $this->today ?? CarbonImmutable::today();
        [$first, $last] = $days;
        $open = $today->day >= $first && $today->day <= $last;
        $next = $today->day > $last ? $today->addMonthNoOverflow()->day($first) : $today->day($first);

        return ['first' => $first, 'last' => $last, 'open' => $open, 'next' => $open ? $today : $next];
    }
}
