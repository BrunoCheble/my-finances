<?php

namespace App\Meters\Invoices;

use App\Meters\ElectricityCalculator;
use App\Meters\GasCalculator;
use App\Meters\MeterOverview;
use App\Meters\Period;
use App\Meters\WaterCalculator;

/**
 * Recalculates an imported invoice with the stored rules (config/meters.php) and compares the totals.
 * A different total means some rule changed (a price, a tax, VAT, a tier limit); the notes say what
 * probably changed, so the PDF can be sent to update the rules.
 */
final class InvoiceChecker
{
    /** Totals closer than this are the same invoice (cents rounding). */
    private const TOLERANCE = 0.02;

    /**
     * Notes are translation keys, or [key, replacements].
     *
     * @return array{status: string, calculated: ?float, notes: array} status: ok | changed | new_supplier | not_checked
     */
    public function check(ParsedMeterInvoice $inv, string $text, array $config): array
    {
        // another company: the stored prices and rules are not its own
        if ($inv->supplier !== ($config['supplier_key'] ?? '')) {
            return ['status' => 'new_supplier', 'calculated' => null, 'notes' => ['New supplier: the stored rules are from another company.']];
        }

        // a correction invoice returns earlier estimates: its total is not one period of consumption
        if (str_contains($text, 'Devolução')) {
            return ['status' => 'not_checked', 'calculated' => null, 'notes' => ['Correction invoice (returns earlier estimates): not checked.']];
        }

        $tariff = MeterOverview::tariffOn($config['versions'], $inv->periodEnd);
        $period = new Period($inv->periodStart, $inv->periodEnd);
        $notes = [];

        $calculated = match ($inv->service) {
            'electricity' => $this->electricity($inv, $text, $period, $tariff),
            'gas' => $this->gas($inv, $text, $period, $config, $tariff),
            'water' => $this->water($inv, $text, $period, $tariff, $notes),
        };
        if ($calculated === null) {
            return ['status' => 'not_checked', 'calculated' => null, 'notes' => ['The billed consumption was not found: not checked.']];
        }

        if (abs($calculated - $inv->total) <= self::TOLERANCE) {
            return ['status' => 'ok', 'calculated' => $calculated, 'notes' => []];
        }

        $missing = $this->missingPrices($inv->service, $text, $tariff);
        foreach ($missing as $label => $price) {
            $notes[] = ['Price not on the invoice: :label (:price).', ['label' => $label, 'price' => rtrim(rtrim(number_format($price, 6, ',', ''), '0'), ',')]];
        }
        if (! $missing && ! $notes) {
            $notes[] = 'The prices match: a tier limit, a tax or VAT probably changed.';
        }

        return ['status' => 'changed', 'calculated' => $calculated, 'notes' => $notes];
    }

    private function electricity(ParsedMeterInvoice $inv, string $text, Period $period, array $tariff): ?float
    {
        if (! preg_match('/Energia Simples \(medida\)\s+(\d+) kWh/u', $text, $m)) {
            return null;
        }
        // plan discounts printed on the invoice ("Desconto Potencia −0,09€ 23%")
        $adjustments = [];
        if (preg_match_all('/Desconto[^\n]*?[−-]\s?([\d.]*\d,\d{2})\s?€[^\n]*?(6|23)\s?%/u', $text, $all, PREG_SET_ORDER)) {
            foreach ($all as $d) {
                $adjustments[] = ['description' => 'Desconto', 'amount' => -(float) str_replace(['.', ','], ['', '.'], $d[1]), 'vat' => $d[2]];
            }
        }

        return (new ElectricityCalculator())->bill($period, (float) $m[1], $tariff, $adjustments)->total();
    }

    private function gas(ParsedMeterInvoice $inv, string $text, Period $period, array $config, array $tariff): ?float
    {
        // energy lines of the supplier part (the access part repeats them): one per price version
        $part = explode('Tarifas de Acesso', $text)[0];
        if (! preg_match_all('/(\d{2}\/\d{2}\/\d{4}) - (\d{2}\/\d{2}\/\d{4}) Energia[^\n]*?\s(\d+) kWh/u', $part, $lines, PREG_SET_ORDER)) {
            return null;
        }
        $segments = array_map(function ($l) use ($config) {
            $p = new Period($this->ymd($l[1]), $this->ymd($l[2]));

            return ['period' => $p, 'kwh' => (float) $l[3], 'tariff' => MeterOverview::tariffOn($config['versions'], $p->from->toDateString())];
        }, $lines);

        return (new GasCalculator())->billSegments($period, $segments, $tariff)->total();
    }

    private function water(ParsedMeterInvoice $inv, string $text, Period $period, array $tariff, array &$notes): float
    {
        $calc = new WaterCalculator();
        // the m³ billed in each tier: different from our split means the tier limits changed
        if (preg_match_all('/Tarifa variável água\s+(\d)\s.*?Empresa\s?([\d.]+) m/u', $text, $tiers, PREG_SET_ORDER)) {
            $billed = [];
            foreach ($tiers as $t) {
                $billed[(int) $t[1] - 1] = round((float) $t[2], 3);
            }
            $ours = $calc->splitInTiers($inv->consumption(), $period->days(), $tariff['tiers']);
            if (array_values($billed) != $ours) {
                $notes[] = ['The m³ per tier are different (invoice :billed, calculated :ours): the tier limits changed.', ['billed' => implode(' / ', $billed), 'ours' => implode(' / ', $ours)]];
            }
        }

        return $calc->bill($period, $inv->consumption(), $tariff)->total();
    }

    /** Stored prices that do not appear on the invoice text. */
    private function missingPrices(string $service, string $text, array $tariff): array
    {
        $prices = match ($service) {
            'electricity' => [
                'potência (comercialização)' => $tariff['power_day']['commercial'], 'potência (acesso)' => $tariff['power_day']['access'],
                'energia (comercialização)' => $tariff['energy_kwh']['commercial'], 'energia (acesso)' => $tariff['energy_kwh']['access'],
                'taxa DGEG' => $tariff['dgeg_month'], 'contribuição audiovisual' => $tariff['cav_month'], 'IEC' => $tariff['iec_kwh'],
            ],
            'gas' => [
                'termo fixo (comercialização)' => $tariff['fixed_day']['commercial'], 'termo fixo (acesso)' => $tariff['fixed_day']['access'],
                'energia (comercialização)' => $tariff['energy_kwh']['commercial'], 'energia (acesso)' => $tariff['energy_kwh']['access'],
                'ISP CIEC' => $tariff['isp_ciec_kwh'], 'ISP CO2' => $tariff['isp_co2_kwh'],
                'taxa de subsolo (fixa)' => $tariff['subsoil_day'], 'taxa de subsolo (variável)' => $tariff['subsoil_kwh'],
            ],
            'water' => [
                'água escalão 1' => $tariff['water_m3'][0], 'saneamento escalão 1' => $tariff['sanitation_m3'][0],
                'tarifa fixa água' => $tariff['water_day'], 'tarifa fixa saneamento' => $tariff['sanitation_day'],
                'RSU' => $tariff['rsu_m3'], 'TRH água' => $tariff['trh_water_m3'], 'TRH águas residuais' => $tariff['trh_wastewater_m3'], 'TGR' => $tariff['tgr_m3'],
            ],
        };

        preg_match_all('/\d+,\d+/u', $text, $numbers);
        $found = array_map(fn ($n) => (float) str_replace(',', '.', $n), $numbers[0]);

        return array_filter($prices, function ($price) use ($found) {
            foreach ($found as $n) {
                if (abs($n - $price) < 0.00006) {
                    return false;
                }
            }

            return true;
        });
    }

    private function ymd(string $dmy): string
    {
        [$d, $m, $y] = explode('/', $dmy);

        return "{$y}-{$m}-{$d}";
    }
}
