<?php

use App\Meters\OfferComparison;
use App\Models\MeterInvoice;
use App\Models\User;

require_once __DIR__ . '/../Fixtures/meter-invoices.php';

function lastElectricityInvoice(User $user): MeterInvoice
{
    return MeterInvoice::create([
        'user_id' => $user->id, 'service' => 'electricity', 'supplier' => 'galp', 'document' => 'TEST-1',
        'period_start' => '2026-10-21', 'period_end' => '2026-11-20', 'read_from' => '2026-10-20', 'read_on' => '2026-11-20',
        'start_value' => 810, 'end_value' => 1000, 'total' => 48.99, 'estimated' => false,
    ]);
}

it('recalculates the last invoice with the current prices to the cent', function () {
    $invoice = lastElectricityInvoice(User::factory()->create());

    // Galp today: 0,373 €/day and 0,1561 €/kWh (supplier + access, without VAT)
    $cmp = (new OfferComparison())->compare('electricity', config('meters.electricity'), $invoice, ['name' => 'Galp', 'day' => 0.373, 'kwh' => 0.1561]);

    expect($cmp['current']->total())->toBe(48.99)
        ->and($cmp['offer']->total())->toBe(48.99)
        ->and($cmp['difference'])->toEqual(0);
});

it('shows how much a cheaper offer saves per invoice and per year', function () {
    $invoice = lastElectricityInvoice(User::factory()->create());

    $cmp = (new OfferComparison())->compare('electricity', config('meters.electricity'), $invoice, ['name' => 'EDP', 'day' => 0.35, 'kwh' => 0.14]);

    expect($cmp['difference'])->toBeLessThan(0)
        ->and($cmp['per_year'])->toBe(round($cmp['difference'] / 31 * 365, 2));
});

it('compares gas offers and not water (one supplier), always on the last invoice', function () {
    $gas = fakeMeterInvoice(User::factory()->create(), 'gas');
    expect((new OfferComparison())->compare('gas', config('meters.gas'), $gas, ['name' => 'X', 'day' => 0.12, 'kwh' => 0.06]))->not->toBeNull()
        ->and((new OfferComparison())->compare('gas', config('meters.gas'), null, ['name' => 'X', 'day' => 0.12, 'kwh' => 0.06]))->toBeNull()
        ->and((new OfferComparison())->compare('water', config('meters.water'), null, ['name' => 'X', 'day' => 0.1, 'kwh' => 0.1]))->toBeNull();
});

it('shows the result of the comparison on the electricity tab', function () {
    $user = User::factory()->create();
    lastElectricityInvoice($user);

    $this->actingAs($user)->get(route('meters.index', ['tab' => 'electricity', 'offer_service' => 'electricity', 'offer_name' => 'EDP', 'offer_day' => 0.35, 'offer_kwh' => 0.14]))
        ->assertOk()
        ->assertViewHas('comparison', fn ($c) => $c['name'] === 'EDP' && $c['difference'] < 0)
        ->assertSee(__('Compare offer'));
});
