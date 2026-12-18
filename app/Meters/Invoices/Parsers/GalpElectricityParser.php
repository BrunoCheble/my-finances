<?php

namespace App\Meters\Invoices\Parsers;

use App\Meters\Invoices\InvalidMeterInvoice;
use App\Meters\Invoices\ParsedMeterInvoice;

/** Galp (Petrogal): electricity, simple tariff, smart meter with cheias/ponta/vazio registers. */
final class GalpElectricityParser implements SupplierInvoiceParser
{
    use ReadsInvoiceText;

    public function supplier(): string
    {
        return 'galp';
    }

    public function supports(string $text): bool
    {
        $low = mb_strtolower($text);

        return str_contains($low, 'galp') && str_contains($low, 'energia simples');
    }

    public function parse(string $t): ParsedMeterInvoice
    {
        [$from, $to] = $this->period($t);
        // a meter swap prints one block per meter: the last one is the meter in use
        $block = $this->after($t, 'Nº de Contador:', last: true);
        $registers = [];
        $start = 0.0;
        foreach (['Cheias' => 'cheias', 'Ponta' => 'ponta', 'Vazio' => 'vazio'] as $label => $key) {
            if (! preg_match('/' . $label . '\s+(\d+) kWh\s+(\d+) kWh\s+(\d+) kWh/u', $block, $m)) {
                throw new InvalidMeterInvoice('Could not find the meter readings in the invoice.');
            }
            $start += (float) $m[1];
            $registers[$key] = (float) $m[3];
        }
        preg_match('/(\d{2}\/\d{2}\/\d{4})\s+(\d{2}\/\d{2}\/\d{4})/', $block, $d);

        return new ParsedMeterInvoice(
            service: 'electricity',
            supplier: 'galp',
            document: $this->match('/Doc Nº:\s*(\d+)/u', $t),
            periodStart: $from,
            periodEnd: $to,
            readFrom: isset($d[1]) ? $this->dmy($d[1]) : $from,
            readOn: isset($d[2]) ? $this->dmy($d[2]) : $to,
            startValue: $start,
            endValue: array_sum($registers),
            total: $this->money($this->match('/^TOTAL\s+([\d.,]+)\s*€/mu', $t)),
            estimated: $this->endEstimated($block),
            registers: $registers,
            dueDate: $this->ptDate($t, '/DATA LIMITE DE\s+PAGAMENTO\s+(\d{1,2} [A-Z]{3} \d{4})/u'),
        );
    }
}
