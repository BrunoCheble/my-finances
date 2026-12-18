<?php

namespace App\Meters\Invoices\Parsers;

use App\Meters\Invoices\ParsedMeterInvoice;

/** Reads the invoices of one supplier. Add a supplier by creating a parser and listing it in MeterInvoiceParser. */
interface SupplierInvoiceParser
{
    /** Key of the supplier, the same as 'supplier_key' in config/meters.php. */
    public function supplier(): string;

    public function supports(string $text): bool;

    public function parse(string $text): ParsedMeterInvoice;
}
