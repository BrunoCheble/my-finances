<?php

namespace App\Meters\Invoices\Parsers;

use App\Meters\Invoices\InvalidMeterInvoice;
use App\Meters\Invoices\ParsedMeterInvoice;

/** Águas de S. João: water, sanitation and urban waste of S. João da Madeira. */
final class AguasSaoJoaoWaterParser implements SupplierInvoiceParser
{
    use ReadsInvoiceText;

    public function supplier(): string
    {
        return 'aguas-sjoao';
    }

    public function supports(string $text): bool
    {
        $low = mb_strtolower($text);

        return str_contains($low, 'aguasdesjoao') || str_contains($low, 'águas de s. joão');
    }

    public function parse(string $t): ParsedMeterInvoice
    {
        // "Contador n.º  Leitura Anterior Leitura Atual / <meter> 2026/09/09 2026/11/10 / 1978 2000"
        if (! preg_match('/Leitura Anterior\s+Leitura Atual\s+\S+\s+(\d{4}\/\d{2}\/\d{2})\s+(\d{4}\/\d{2}\/\d{2})\s+(\d+(?:[.,]\d+)?)\s+(\d+(?:[.,]\d+)?)/u', $t, $m)) {
            throw new InvalidMeterInvoice('Could not find the meter readings in the invoice.');
        }
        $from = str_replace('/', '-', $m[1]);
        $to = str_replace('/', '-', $m[2]);

        return new ParsedMeterInvoice(
            service: 'water',
            supplier: 'aguas-sjoao',
            document: trim($this->match('/FATURA\/RECIBO N\.º\s*([A-Z]+ [\d\/]+)/u', $t)),
            periodStart: \Carbon\CarbonImmutable::parse($from)->addDay()->toDateString(),
            periodEnd: $to,
            readFrom: $from,
            readOn: $to,
            startValue: $this->money($m[3]),
            endValue: $this->money($m[4]),
            total: $this->money($this->match('/Total da Fatura \(€\)\s*:\s*([\d.,]+)/u', $t)),
            // "Tipo Leitura: Empresa" = read by the water company; an estimate says so instead
            dueDate: preg_match('/Data Limite de Pagamento\s*:\s*(\d{4})\/(\d{2})\/(\d{2})/u', $t, $due) ? "{$due[1]}-{$due[2]}-{$due[3]}" : null,
            estimated: preg_match('/^\s*(\pL+)\s+[\d.,]+\s*\(m/mu', $t, $type) === 1 && str_starts_with(mb_strtolower($type[1]), 'estim'),
        );
    }
}
