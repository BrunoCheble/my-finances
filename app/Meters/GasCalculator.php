<?php

namespace App\Meters;

/**
 * Natural gas bill (Portugal, low pressure), as printed by CUR Gás Natural:
 * - fixed term per day and energy per kWh, split in supplier and network access parts;
 *   prices change during the year, so a bill can have one segment per price version;
 * - taxes on the whole period: ISP (CIEC and CO2) and the municipal subsoil fee (fixed + per kWh);
 * - VAT 6% on the access fixed term, 23% on everything else (subsoil fee in its own VAT group).
 *
 * The meter counts m³; the bill counts kWh = m³ x conversion factor (changes monthly), rounded to the unit.
 *
 * Tariff keys: fixed_day[commercial|access], energy_kwh[commercial|access],
 * isp_ciec_kwh, isp_co2_kwh, subsoil_day, subsoil_kwh.
 */
final class GasCalculator
{
    public const VAT = ['6' => 0.06, '23' => 0.23, 'subsoil' => 0.23];

    public static function kwhFromCubicMeters(float $m3, float $factor): int
    {
        return (int) round($m3 * $factor);
    }

    public function bill(Period $period, float $kwh, array $tariff): Bill
    {
        return $this->billSegments($period, [['period' => $period, 'kwh' => $kwh, 'tariff' => $tariff]], $tariff);
    }

    /**
     * @param array<int, array{period: Period, kwh: float, tariff: array}> $segments one per price version
     * @param array $taxTariff tariff whose taxes apply to the whole period
     */
    public function billSegments(Period $period, array $segments, array $taxTariff): Bill
    {
        $bill = new Bill(self::VAT);

        foreach (['commercial' => 'Comercialização', 'access' => 'Tarifas de Acesso'] as $part => $section) {
            foreach ($segments as $s) {
                $vat = $part === 'access' ? '6' : '23';
                $bill->add($section, 'Termo fixo', $s['period']->days(), $s['tariff']['fixed_day'][$part], $vat);
            }
            foreach ($segments as $s) {
                $bill->add($section, 'Energia', $s['kwh'], $s['tariff']['energy_kwh'][$part], '23');
            }
        }

        $kwh = array_sum(array_column($segments, 'kwh'));
        $bill->add('Taxas e Impostos', 'ISP (CIEC)', $kwh, $taxTariff['isp_ciec_kwh'], '23');
        $bill->add('Taxas e Impostos', 'ISP (CO2)', $kwh, $taxTariff['isp_co2_kwh'], '23');
        $bill->add('Taxas e Impostos', 'Taxa de ocupação do subsolo (fixa)', $period->days(), $taxTariff['subsoil_day'], 'subsoil');
        $bill->add('Taxas e Impostos', 'Taxa de ocupação do subsolo (variável)', $kwh, $taxTariff['subsoil_kwh'], 'subsoil');

        return $bill;
    }
}
