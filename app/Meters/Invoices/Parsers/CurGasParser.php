<?php

namespace App\Meters\Invoices\Parsers;

use App\Meters\Invoices\InvalidMeterInvoice;
use App\Meters\Invoices\ParsedMeterInvoice;

/** CUR Gás Natural (Lusitaniagás): natural gas, meter in m³ converted to kWh. */
final class CurGasParser implements SupplierInvoiceParser
{
    use ReadsInvoiceText;

    public function supplier(): string
    {
        return 'cur';
    }

    public function supports(string $text): bool
    {
        return str_contains(mb_strtolower($text), 'curgasnatural');
    }

    public function parse(string $t): ParsedMeterInvoice
    {
        [$from, $to] = $this->period($t);
        $block = $this->after($t, 'LEITURAS / CONSUMOS');
        $flat = preg_replace('/\s+/u', ' ', $block);
        // meter readings ("2.506m 3") and consumptions ("55 m 3 x 11.253023 = 619 kWh"), in order
        preg_match_all('/([\d.]+) ?m ?3(?: x ([\d.]+) =)?/u', $flat, $tokens, PREG_SET_ORDER);
        $readings = [];
        $factor = null;
        foreach ($tokens as $tok) {
            if (isset($tok[2]) && $tok[2] !== '') {
                $factor = (float) $tok[2]; // consumption line: the factor of the last one is the most recent
            } else {
                $readings[] = $this->money($tok[1]);
            }
        }
        if (count($readings) < 2) {
            throw new InvalidMeterInvoice('Could not find the meter readings in the invoice.');
        }
        preg_match_all('/\d{2}\/\d{2}\/\d{4}/', $block, $dates);

        return new ParsedMeterInvoice(
            service: 'gas',
            supplier: 'cur',
            document: $this->match('/Nº Documento:\s*(\d+)/u', $t),
            periodStart: $from,
            periodEnd: $to,
            readFrom: $this->dmy($dates[0][0] ?? $from),
            readOn: $this->dmy(end($dates[0]) ?: $to),
            startValue: $readings[0],
            endValue: end($readings),
            total: $this->money($this->lastMatch('/^Total\s+([\d.,]+)\s*€/mu', $t)),
            estimated: $this->endEstimated($block),
            conversionFactor: $factor,
            dueDate: $this->ptDate($t, '/pode pagar até\s+(\d{1,2} [A-Z]{3} \d{4})/u'),
        );
    }
}
