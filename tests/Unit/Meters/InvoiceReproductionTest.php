<?php

/*
 * The calculators must reproduce the real invoices of the house to the cent.
 * Values from the PDFs: Galp (electricity), CUR Gás Natural (gas), Águas de S. João (water).
 */

use App\Meters\ElectricityCalculator;
use App\Meters\GasCalculator;
use App\Meters\Period;
use App\Meters\WaterCalculator;

function meterTariff(string $service, int $version = -1): array
{
    $versions = require __DIR__ . '/../../../config/meters.php';

    return array_slice($versions[$service]['versions'], $version, 1)[0];
}

// ---------- electricity (Galp) ----------

it('reproduces the electricity invoice of 21/10 to 20/11/2026 (190 kWh)', function () {
    $bill = (new ElectricityCalculator())->bill(new Period('2026-10-21', '2026-11-20'), 190, meterTariff('electricity'));

    expect($bill->vat()['6']['base'])->toBe(32.51)
        ->and($bill->vat()['23']['base'])->toBe(11.63)
        ->and($bill->vat()['iec']['base'])->toBe(0.19)
        ->and($bill->vatTotal())->toBe(4.66)
        ->and($bill->total())->toBe(48.99);
});

it('reproduces the electricity invoice of 21/09 to 20/10/2026 (161 kWh, with plan discounts)', function () {
    $bill = (new ElectricityCalculator())->bill(new Period('2026-09-21', '2026-10-20'), 161, meterTariff('electricity'), [
        ['description' => 'Desconto Potência', 'amount' => -0.09, 'vat' => '23'],
        ['description' => 'Desconto Energia', 'amount' => -0.19, 'vat' => '6'],
    ]);

    expect($bill->vat()['6']['base'])->toBe(27.79)
        ->and($bill->vatTotal())->toBe(4.28)
        ->and($bill->total())->toBe(43.40);
});

it('sums the registers of a smart meter (vazio, cheias, ponta)', function () {
    expect(ElectricityCalculator::consumption([0, 0, 0], [55, 32, 40]))->toEqual(127);
});

it('charges 23% VAT on the energy above 200 kWh per 30 days', function () {
    $bill = (new ElectricityCalculator())->bill(new Period('2026-11-21', '2026-12-20'), 250, meterTariff('electricity'));

    $above = array_filter($bill->lines, fn ($l) => $l->vatGroup === '23' && str_starts_with($l->description, 'Energia'));
    expect(array_sum(array_map(fn ($l) => $l->quantity, $above)))->toEqual(50 * 2); // commercial + access lines
});

// ---------- gas (CUR) ----------

it('converts the gas meter m³ to kWh like the invoice', function () {
    expect(GasCalculator::kwhFromCubicMeters(44, 11.275286))->toBe(496)
        ->and(GasCalculator::kwhFromCubicMeters(48, 11.386345))->toBe(547);
});

it('reproduces the gas invoice of 05/11 to 04/12/2026 (547 kWh)', function () {
    $bill = (new GasCalculator())->bill(new Period('2026-11-05', '2026-12-04'), 547, meterTariff('gas'));

    expect($bill->section('Comercialização'))->toBe(15.74)
        ->and($bill->vat()['6']['base'])->toBe(1.55)
        ->and($bill->vatTotal())->toBe(11.38)
        ->and($bill->total())->toBe(62.02);
});

it('reproduces the gas invoice of 05/09 to 04/10/2026 (price change on 01/10)', function () {
    $sep = meterTariff('gas', 0);
    $oct = meterTariff('gas', 1);
    $bill = (new GasCalculator())->billSegments(new Period('2026-09-05', '2026-10-04'), [
        ['period' => new Period('2026-09-05', '2026-09-30'), 'kwh' => 428, 'tariff' => $sep],
        ['period' => new Period('2026-10-01', '2026-10-04'), 'kwh' => 68, 'tariff' => $oct],
    ], $oct);

    expect($bill->section('Comercialização'))->toBe(13.09)
        ->and($bill->section('Tarifas de Acesso'))->toBe(20.91)
        ->and($bill->section('Taxas e Impostos'))->toBe(10.50)
        ->and($bill->vatTotal())->toBe(9.98)
        ->and($bill->total())->toBe(54.48);
});

// ---------- water (Águas de S. João) ----------

it('scales the water tiers to the days of the bill', function () {
    $calc = new WaterCalculator();

    expect($calc->splitInTiers(37, 63, [5, 15, 25]))->toBe([10.5, 21.0, 5.5])
        ->and($calc->splitInTiers(22, 62, [5, 15, 25]))->toBe([10.333, 11.667]);
});

it('reproduces the water invoices of 2026', function (string $from, string $to, float $m3, float $total) {
    $bill = (new WaterCalculator())->bill(new Period($from, $to), $m3, meterTariff('water'));

    expect($bill->total())->toBe($total)
        ->and($bill->approximate)->toBeFalse();
})->with([
    'May-Jul (58 days, 28 m³)' => ['2026-05-12', '2026-07-08', 28, 126.92],
    'Jul-Sep (63 days, 37 m³)' => ['2026-07-09', '2026-09-09', 37, 184.39],
    'Sep-Nov (62 days, 22 m³)' => ['2026-09-10', '2026-11-10', 22, 99.83],
]);

it('marks the water bill as approximate above the last known tier', function () {
    $bill = (new WaterCalculator())->bill(new Period('2026-11-11', '2026-12-10'), 30, meterTariff('water'));

    expect($bill->approximate)->toBeTrue();
});
