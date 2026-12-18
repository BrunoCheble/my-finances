<?php

namespace App\Meters;

/**
 * Electricity bill (Portugal, low voltage, simple tariff), as printed by Galp:
 * - contracted power per day and energy per kWh, each split in supplier ("Comercialização")
 *   and regulated network access ("Tarifas de Acesso");
 * - DGEG fee and audiovisual contribution per month, special tax (IEC/ISPE) per kWh;
 * - VAT 6% on energy up to the reduced-VAT limit (per 30 days, pro rata), 23% above it;
 *   VAT 23% on power (6% on the access part up to 3,45 kVA), 6% on the audiovisual contribution.
 *
 * Tariff keys: power_kva, power_day[commercial|access], energy_kwh[commercial|access],
 * dgeg_month, cav_month, iec_kwh, reduced_vat_kwh_per_30_days.
 */
final class ElectricityCalculator
{
    public const VAT = ['6' => 0.06, '23' => 0.23, 'iec' => 0.23];

    /**
     * @param array<int, array{description: string, amount: float, vat: string}> $adjustments discounts or corrections
     */
    public function bill(Period $period, float $kwh, array $tariff, array $adjustments = []): Bill
    {
        $bill = new Bill(self::VAT);
        $days = $period->days();
        $kva = (float) $tariff['power_kva'];

        $reducedLimit = $tariff['reduced_vat_kwh_per_30_days'] * $days / 30;
        $reducedKwh = min($kwh, $reducedLimit);
        $fullKwh = max(0, $kwh - $reducedLimit);

        foreach (['commercial' => 'Comercialização', 'access' => 'Tarifas de Acesso'] as $part => $section) {
            // up to 3,45 kVA the regulated part of the power term has reduced VAT
            $powerVat = $part === 'access' && $kva <= 3.45 ? '6' : '23';
            $bill->add($section, "Potência contratada {$kva} kVA", $days, $tariff['power_day'][$part], $powerVat);
            $bill->add($section, 'Energia', $reducedKwh, $tariff['energy_kwh'][$part], '6');
            if ($fullKwh > 0) {
                $bill->add($section, 'Energia acima do limite de IVA reduzido', $fullKwh, $tariff['energy_kwh'][$part], '23');
            }
        }

        $months = max(1, (int) round($days / 30));
        $bill->add('Taxas e Impostos', 'Taxa DGEG', $months, $tariff['dgeg_month'], '23');
        $bill->add('Taxas e Impostos', 'Contribuição Audiovisual', $months, $tariff['cav_month'], '6');
        $bill->add('Taxas e Impostos', 'Imposto especial de consumo (IEC)', $kwh, $tariff['iec_kwh'], 'iec');

        foreach ($adjustments as $adj) {
            $bill->addAmount('Descontos', $adj['description'], 1, $adj['amount'], $adj['amount'], $adj['vat']);
        }

        return $bill;
    }

    /** Consumption between two readings; a smart meter shows several registers (vazio, cheias, ponta). */
    public static function consumption(array $previousRegisters, array $currentRegisters): float
    {
        return array_sum($currentRegisters) - array_sum($previousRegisters);
    }
}
