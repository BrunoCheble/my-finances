<?php

namespace App\Meters;

/**
 * Water bill (Águas de S. João, domestic), usually every ~2 months:
 * - water and sanitation by consumption tiers; tier limits are per 30 days and
 *   scaled to the days of the bill (5 m³ becomes 10,5 m³ on a 63-day bill), quantities with 3 decimals;
 * - fixed terms per day (water, sanitation, urban waste);
 * - urban waste (RSU) per m³, water resources fees (TRH) and waste management fee (TGR) per m³;
 * - VAT 6% on water, sanitation and TRH; urban waste and TGR are exempt.
 *
 * Tariff keys: tiers (limits in m³ per 30 days; the last tier has no limit), water_m3[], sanitation_m3[]
 * (one price per tier), water_day, sanitation_day, rsu_day, rsu_m3, trh_water_m3, trh_wastewater_m3, tgr_m3.
 */
final class WaterCalculator
{
    public const VAT = ['6' => 0.06, '0' => 0.0];

    public function bill(Period $period, float $m3, array $tariff): Bill
    {
        $bill = new Bill(self::VAT);
        $days = $period->days();

        $tiers = $this->splitInTiers($m3, $days, $tariff['tiers']);
        $prices = count($tariff['water_m3']);
        foreach (['water' => 'Água', 'sanitation' => 'Saneamento'] as $part => $section) {
            foreach ($tiers as $i => $qty) {
                if ($i >= $prices) {
                    $bill->approximate = true; // tier not in the tariff: priced as the last known one
                }
                $price = $tariff["{$part}_m3"][min($i, $prices - 1)];
                $bill->add($section, 'Tarifa variável escalão ' . ($i + 1), $qty, $price, '6');
            }
            $bill->add($section, 'Tarifa fixa', $days, $tariff["{$part}_day"], '6');
        }

        $bill->add('Resíduos', 'RSU - tarifa volumétrica', $m3, $tariff['rsu_m3'], '0');
        $bill->add('Resíduos', 'RSU - tarifa fixa', $days, $tariff['rsu_day'], '0');

        $bill->add('Estado', 'Taxa de Recursos Hídricos - água', $m3, $tariff['trh_water_m3'], '6');
        $bill->add('Estado', 'Taxa de Recursos Hídricos - águas residuais', $m3, $tariff['trh_wastewater_m3'], '6');
        $bill->add('Estado', 'Taxa de Gestão de Resíduos', $m3, $tariff['tgr_m3'], '0');

        return $bill;
    }

    /**
     * @param float[] $limits upper limit of each tier, in m³ per 30 days
     * @return float[] m³ in each tier (3 decimals), only tiers with consumption
     */
    public function splitInTiers(float $m3, int $days, array $limits): array
    {
        $result = [];
        $previous = 0.0;
        $left = $m3;
        foreach ($limits as $limit) {
            if ($left <= 0) {
                return $result;
            }
            $width = round($limit * $days / 30, 3) - round($previous * $days / 30, 3);
            $qty = round(min($left, $width), 3);
            $result[] = $qty;
            $left = round($left - $qty, 3);
            $previous = $limit;
        }
        if ($left > 0) {
            $result[] = $left; // above the last limit
        }

        return $result;
    }
}
