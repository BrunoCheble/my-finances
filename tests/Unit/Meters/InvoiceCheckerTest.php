<?php

/*
 * Each imported invoice is recalculated with the stored rules: the same total means the rules still apply;
 * a different one says what probably changed (a price, the tier limits, the supplier).
 */

use App\Meters\Invoices\InvalidMeterInvoice;
use App\Meters\Invoices\InvoiceChecker;
use App\Meters\Invoices\MeterInvoiceParser;

require_once __DIR__ . '/../../Fixtures/meter-invoices.php';

function meterConfig(string $service): array
{
    return (require __DIR__ . '/../../../config/meters.php')[$service];
}

function checkInvoice(string $text, ?array $config = null): array
{
    $inv = (new MeterInvoiceParser())->parse($text);

    return (new InvoiceChecker())->check($inv, $text, $config ?? meterConfig($inv->service));
}

it('confirms the rules of the three suppliers with their last invoices', function (string $text, float $total) {
    $check = checkInvoice($text);

    expect($check['status'])->toBe('ok')
        ->and($check['calculated'])->toBe($total);
})->with([
    'Galp (electricity)' => [GALP_TEXT, 48.99],
    'CUR (gas)' => [CUR_TEXT, 62.02],
    'Águas de S. João (water)' => [AGUAS_TEXT, 99.83],
]);

it('says which price changed when a price is not on the invoice', function () {
    $text = str_replace(['0,09540000', '48,99€'], ['0,10500000', '50,95€'], GALP_TEXT);
    $check = checkInvoice($text);

    expect($check['status'])->toBe('changed')
        ->and($check['notes'])->toContain(['Price not on the invoice: :label (:price).', ['label' => 'energia (comercialização)', 'price' => '0,0954']]);
});

it('detects new tier limits on the water invoice', function () {
    // the company moved the 1st tier to 3 m³ per 30 days: 6,2 m³ in it instead of 10,333
    $text = str_replace(['Empresa10.333 m', 'Empresa11.667 m', '99,83'], ['Empresa6.2 m', 'Empresa15.8 m', '105,10'], AGUAS_TEXT);
    $check = checkInvoice($text);

    expect($check['status'])->toBe('changed')
        ->and($check['notes'][0][0])->toContain('the tier limits changed');
});

it('flags an invoice of another supplier than the stored rules', function () {
    $config = meterConfig('electricity');
    $config['supplier_key'] = 'edp'; // rules of the previous company

    expect(checkInvoice(GALP_TEXT, $config)['status'])->toBe('new_supplier');
});

it('does not check correction invoices', function () {
    expect(checkInvoice(CUR_CORRECTION_TEXT . "\nDevolução Energia (estimada)")['status'])->toBe('not_checked');
});

it('names the company of an invoice it cannot read yet', function () {
    try {
        (new MeterInvoiceParser())->parse("EDP Comercial\nwww.edp.pt\nFatura de Eletricidade\nPotência contratada 4,6 kVA\nConsumo 210 kWh");
        $this->fail('should not read it');
    } catch (InvalidMeterInvoice $e) {
        expect($e->replace)->toBe(['supplier' => 'EDP', 'service' => 'electricity']);
    }
});
