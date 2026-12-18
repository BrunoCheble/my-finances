<?php

namespace App\Meters;

use App\Models\MeterInvoice;

/**
 * "Would another company be cheaper?": the last invoice recalculated with the prices of an offer.
 *
 * Network access tariffs, taxes and VAT are the same with any supplier in Portugal; what changes is the price
 * of the power/fixed term per day and of the energy per kWh (offers show them without VAT, access included).
 * The access part stays the regulated one, so VAT is split exactly as on a real invoice.
 */
final class OfferComparison
{
    /**
     * @param array{name: string, day: float, kwh: float} $offer prices without VAT
     * @return array{name: string, period: Period, consumption: float, current: Bill, offer: Bill, difference: float, per_year: float}|null
     */
    public function compare(string $service, array $config, ?MeterInvoice $invoice, array $offer): ?array
    {
        if (! in_array($service, ['electricity', 'gas'], true)) {
            return null; // water has a single (municipal) supplier
        }

        if (! $invoice) {
            return null; // the comparison is made on the user's last invoice
        }
        // the period and consumption of the last invoice
        $period = new Period($invoice->period_start->toDateString(), $invoice->period_end->toDateString());
        $consumption = $invoice->consumption() * $period->days() / max(1, (int) $invoice->read_from->diffInDays($invoice->read_on));
        $consumption = round($consumption, 3);

        $tariff = MeterOverview::tariffOn($config['versions'], $period->to->toDateString());
        $theirs = $tariff;
        $dayKey = $service === 'electricity' ? 'power_day' : 'fixed_day';
        // the offer price includes the regulated access part: the supplier part is the rest
        $theirs[$dayKey]['commercial'] = $offer['day'] - $tariff[$dayKey]['access'];
        $theirs['energy_kwh']['commercial'] = $offer['kwh'] - $tariff['energy_kwh']['access'];

        if ($service === 'electricity') {
            $current = (new ElectricityCalculator())->bill($period, $consumption, $tariff);
            $other = (new ElectricityCalculator())->bill($period, $consumption, $theirs);
        } else {
            $kwh = GasCalculator::kwhFromCubicMeters($consumption, $invoice?->conversion_factor ?: $config['conversion_factor']);
            $current = (new GasCalculator())->bill($period, $kwh, $tariff);
            $other = (new GasCalculator())->bill($period, $kwh, $theirs);
        }

        $difference = Bill::cents($other->total() - $current->total());

        return [
            'name' => $offer['name'],
            'period' => $period,
            'consumption' => $consumption,
            'current' => $current,
            'offer' => $other,
            'difference' => $difference,
            'per_year' => Bill::cents($difference / $period->days() * 365),
        ];
    }

    /** Current prices (supplier + access, without VAT), as an offer shows them. */
    public static function currentPrices(string $service, array $tariff): array
    {
        $dayKey = $service === 'electricity' ? 'power_day' : 'fixed_day';

        return [
            'day' => round($tariff[$dayKey]['commercial'] + $tariff[$dayKey]['access'], 6),
            'kwh' => round($tariff['energy_kwh']['commercial'] + $tariff['energy_kwh']['access'], 6),
        ];
    }
}
