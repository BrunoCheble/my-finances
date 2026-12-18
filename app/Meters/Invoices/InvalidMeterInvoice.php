<?php

namespace App\Meters\Invoices;

/** An invoice that cannot be read; the message is a translation key, with its replacements. */
final class InvalidMeterInvoice extends \RuntimeException
{
    public function __construct(string $message, public readonly array $replace = [])
    {
        parent::__construct($message);
    }
}
