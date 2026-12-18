<?php

/*
 * Text as extracted from the real PDFs (PdfTextExtractor), cut to the parts the parser reads
 * and without personal data (names, addresses, tax numbers, bank accounts).
 */

use App\Meters\Invoices\InvalidMeterInvoice;
use App\Meters\Invoices\MeterInvoiceParser;

require_once __DIR__ . '/../../Fixtures/meter-invoices.php';

it('reads the electricity invoice: period, registers and total', function () {
    $i = (new MeterInvoiceParser())->parse(GALP_TEXT);

    expect($i->service)->toBe('electricity')
        ->and($i->document)->toBe('100000000001')
        ->and([$i->periodStart, $i->periodEnd])->toBe(['2026-10-21', '2026-11-20'])
        ->and([$i->readFrom, $i->readOn])->toBe(['2026-10-20', '2026-11-20'])
        ->and($i->registers)->toBe(['cheias' => 552.0, 'ponta' => 470.0, 'vazio' => 495.0])
        ->and($i->consumption())->toEqual(190)
        ->and($i->days())->toBe(31)
        ->and($i->total)->toBe(48.99)
        ->and($i->dueDate)->toBe('2026-12-14')
        ->and($i->estimated)->toBeFalse();
});

it('reads the gas invoice: m³ readings, conversion factor and estimate flag', function () {
    $i = (new MeterInvoiceParser())->parse(CUR_TEXT);

    expect($i->service)->toBe('gas')
        ->and([$i->startValue, $i->endValue])->toBe([4952.0, 5000.0])
        ->and($i->conversionFactor)->toBe(11.386345)
        ->and($i->readOn)->toBe('2026-12-04')
        ->and($i->total)->toBe(62.02)
        ->and($i->dueDate)->toBe('2027-01-04')
        ->and($i->estimated)->toBeTrue();
});

it('reads a gas correction invoice with several readings', function () {
    $i = (new MeterInvoiceParser())->parse(CUR_CORRECTION_TEXT);

    expect([$i->readFrom, $i->readOn])->toBe(['2026-08-15', '2026-11-04'])
        ->and([$i->startValue, $i->endValue])->toBe([4868.0, 4953.0])
        ->and($i->conversionFactor)->toBe(11.095963)
        ->and($i->estimated)->toBeTrue();
});

it('reads the water invoice: readings read by the company', function () {
    $i = (new MeterInvoiceParser())->parse(AGUAS_TEXT);

    expect($i->service)->toBe('water')
        ->and($i->document)->toBe('FTR 0000001/000001')
        ->and([$i->readFrom, $i->readOn])->toBe(['2026-09-09', '2026-11-10'])
        ->and($i->consumption())->toEqual(22)
        ->and($i->days())->toBe(62)
        ->and($i->total)->toBe(99.83)
        ->and($i->dueDate)->toBe('2026-12-10')
        ->and($i->estimated)->toBeFalse();
});

it('refuses a PDF that is not one of the house invoices', function () {
    (new MeterInvoiceParser())->parse("Extrato bancário\nMovimentos do mês");
})->throws(InvalidMeterInvoice::class);
