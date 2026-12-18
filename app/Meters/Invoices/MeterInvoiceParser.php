<?php

namespace App\Meters\Invoices;

use App\Meters\Invoices\Parsers\AguasSaoJoaoWaterParser;
use App\Meters\Invoices\Parsers\CurGasParser;
use App\Meters\Invoices\Parsers\GalpElectricityParser;

/**
 * Picks the parser of the supplier of an invoice (text extracted from the PDF).
 * An invoice of a supplier without parser (e.g. after changing company) is recognised by name when possible,
 * so the message can say which one to add. Messages of InvalidMeterInvoice are translation keys.
 */
final class MeterInvoiceParser
{
    /** Add a supplier by creating a parser in Parsers/ and listing it here. */
    private const PARSERS = [
        GalpElectricityParser::class,
        CurGasParser::class,
        AguasSaoJoaoWaterParser::class,
    ];

    /** Utility companies in Portugal, to name an invoice that has no parser yet. */
    private const KNOWN_SUPPLIERS = [
        'EDP' => '/\bEDP\b|edp\.pt/u', 'Endesa' => '/endesa/iu', 'Iberdrola' => '/iberdrola/iu', 'Goldenergy' => '/goldenergy/iu',
        'Repsol' => '/repsol/iu', 'Plenitude' => '/plenitude|eni gas/iu', 'MEO Energia' => '/meo energia/iu', 'SU Eletricidade' => '/SU Eletricidade/u',
        'Luzboa' => '/luzboa/iu', 'Coopérnico' => '/coop[ée]rnico/iu', 'Ylce' => '/ylce/iu', 'Muon' => '/\bmuon\b/iu',
        'Galp' => '/galp/iu', 'Lusitaniagás' => '/lusitaniag[áa]s|curgasnatural/iu', 'Floene' => '/floene/iu',
    ];

    public function parse(string $text): ParsedMeterInvoice
    {
        foreach (self::PARSERS as $class) {
            $parser = new $class();
            if ($parser->supports($text)) {
                return $parser->parse($text);
            }
        }

        $supplier = $this->knownSupplier($text);
        $service = $this->service($text);
        if ($supplier || $service) {
            throw new InvalidMeterInvoice('This invoice looks like :supplier (:service): it cannot be read yet. Send the PDF to Claude to add it.', [
                'supplier' => $supplier ?? '?',
                'service' => $service ?? '?',
            ]);
        }

        throw new InvalidMeterInvoice('This PDF is not an electricity, gas or water invoice.');
    }

    private function knownSupplier(string $text): ?string
    {
        foreach (self::KNOWN_SUPPLIERS as $name => $re) {
            if (preg_match($re, $text)) {
                return $name;
            }
        }

        return null;
    }

    /** What the invoice is about, from its words. */
    private function service(string $text): ?string
    {
        $low = mb_strtolower($text);

        return match (true) {
            str_contains($low, 'kwh') && (str_contains($low, 'potência') || str_contains($low, 'eletricidade')) && ! str_contains($low, 'gás natural') => 'electricity',
            str_contains($low, 'gás natural') || str_contains($low, 'gas natural') => 'gas',
            str_contains($low, 'saneamento') || str_contains($low, 'abastecimento de água') => 'water',
            default => null,
        };
    }
}
