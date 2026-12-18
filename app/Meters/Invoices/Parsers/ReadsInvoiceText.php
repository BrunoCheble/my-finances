<?php

namespace App\Meters\Invoices\Parsers;

use App\Meters\Invoices\InvalidMeterInvoice;

/** Helpers to read the text of Portuguese utility invoices (dates like "21 OUT 2026", "1.234,56"). */
trait ReadsInvoiceText
{
    private static array $MONTHS = ['JAN' => 1, 'FEV' => 2, 'MAR' => 3, 'ABR' => 4, 'MAI' => 5, 'JUN' => 6, 'JUL' => 7, 'AGO' => 8, 'SET' => 9, 'OUT' => 10, 'NOV' => 11, 'DEZ' => 12];

    /** The labels above the two reading dates: "Real  Real", "Estimada  Estimada"... the second one is the end reading. */
    protected function endEstimated(string $block): bool
    {
        if (! preg_match('/((?:(?:Real|Estimada)\s+){2,})\d{2}\//u', $block, $m)) {
            return false;
        }
        $labels = preg_split('/\s+/u', trim($m[1]));

        return end($labels) === 'Estimada';
    }

    /** A date like "14 DEZ 2026" found by the pattern, as Y-m-d (null when the invoice does not show it). */
    protected function ptDate(string $t, string $re): ?string
    {
        if (! preg_match($re, $t, $m)) {
            return null;
        }
        [$day, $month, $year] = explode(' ', $m[1]);

        return isset(self::$MONTHS[$month]) ? sprintf('%04d-%02d-%02d', $year, self::$MONTHS[$month], $day) : null;
    }

    /** "Período de Faturação: 21 OUT 2026 a 20 NOV 2026" */
    protected function period(string $t): array
    {
        if (! preg_match('/Período de Faturação:\s*(\d{1,2}) ([A-Z]{3}) (\d{4}) a (\d{1,2}) ([A-Z]{3}) (\d{4})/u', $t, $m)) {
            throw new InvalidMeterInvoice('Could not find the billing period in the invoice.');
        }

        return [
            sprintf('%04d-%02d-%02d', $m[3], self::$MONTHS[$m[2]], $m[1]),
            sprintf('%04d-%02d-%02d', $m[6], self::$MONTHS[$m[5]], $m[4]),
        ];
    }

    protected function after(string $t, string $marker, bool $last = false): string
    {
        $pos = $last ? mb_strrpos($t, $marker) : mb_strpos($t, $marker);
        if ($pos === false) {
            throw new InvalidMeterInvoice('Could not find the meter readings in the invoice.');
        }

        return mb_substr($t, $pos, 700);
    }

    protected function match(string $re, string $t): string
    {
        if (! preg_match($re, $t, $m)) {
            throw new InvalidMeterInvoice('The invoice is missing expected data.');
        }

        return $m[1];
    }

    protected function lastMatch(string $re, string $t): string
    {
        if (! preg_match_all($re, $t, $m)) {
            throw new InvalidMeterInvoice('The invoice is missing expected data.');
        }

        return end($m[1]);
    }

    protected function dmy(string $d): string
    {
        [$day, $month, $year] = explode('/', $d);

        return "{$year}-{$month}-{$day}";
    }

    /** "1.234,56" or "99,83" or "1111" -> float */
    protected function money(string $v): float
    {
        return (float) str_replace(['.', ','], ['', '.'], $v);
    }
}
