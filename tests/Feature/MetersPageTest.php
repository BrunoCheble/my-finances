<?php

use App\Models\MeterReading;
use App\Models\User;

require_once __DIR__ . '/../Fixtures/meter-invoices.php';

it('asks for the last invoice before showing anything', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('meters.index'))
        ->assertOk()
        ->assertSee(__('Import the last invoice of :name to start.', ['name' => mb_strtolower(__('Water'))]))
        ->assertDontSee(__('So far'));
});

it('shows the three meters, estimated from the last invoice while there is no reading', function () {
    $user = User::factory()->create();
    foreach (['electricity', 'gas', 'water'] as $service) {
        fakeMeterInvoice($user, $service);
    }

    $this->actingAs($user)->get(route('meters.index'))
        ->assertOk()
        ->assertSee(__('Electricity'))
        ->assertSee(__('Gas'))
        ->assertSee(__('Water'))
        ->assertSee(__('So far'))
        ->assertSee(__('estimate from the last invoice'));
});

it('estimates the cost so far with the consumption per day of the last imported invoice', function () {
    $user = User::factory()->create();
    App\Models\MeterInvoice::create([
        'user_id' => $user->id, 'service' => 'water', 'document' => 'FTR 1',
        'period_start' => '2026-09-10', 'period_end' => '2026-11-10', 'read_from' => '2026-09-09', 'read_on' => '2026-11-10',
        'start_value' => 1978, 'end_value' => 2000, 'total' => 99.83, 'due_on' => '2026-12-10', 'estimated' => false,
    ]);

    // 22 m³ in 62 days; from 11/11 to 10/12 (30 days) that is ~10,645 m³
    $m = (new App\Meters\MeterOverview(Carbon\CarbonImmutable::parse('2026-12-10')))->forService($user->id, 'water');
    expect($m['estimated'])->toBeTrue()
        ->and($m['start']['date'])->toBe('2026-11-10')
        ->and($m['days'])->toBe(30)
        ->and($m['consumption'])->toEqual(10.645)
        ->and($m['so_far']->total())->toBeGreaterThan(0)
        // the invoice was debited 30 days after its period: the next one too (period ends 10/01)
        ->and($m['projection']['due']->toDateString())->toBe('2027-02-09')
        // filling in the invoice from 11/11 to 10/01 (2 months, like the last one), day 30 of 61
        ->and([$m['projection']['period']->from->toDateString(), $m['projection']['period']->to->toDateString()])->toBe(['2026-11-11', '2027-01-10'])
        ->and($m['projection']['day'])->toBe(30);
});

it('imports the last invoice of each meter on its own tab', function () {
    $user = User::factory()->create();
    $this->mock(App\Statements\PdfTextExtractor::class, fn ($mock) => $mock->shouldReceive('extract')->andReturn(GALP_TEXT, CUR_TEXT));
    $pdf = fn () => Illuminate\Http\UploadedFile::fake()->create('fatura.pdf', 10, 'application/pdf');

    $this->actingAs($user)->post(route('meters.import'), ['service' => 'electricity', 'invoice' => $pdf()])
        ->assertRedirect(route('meters.index', ['tab' => 'electricity']))
        ->assertSessionHas('success');

    // a gas invoice sent on the water tab is refused
    $this->actingAs($user)->post(route('meters.import'), ['service' => 'water', 'invoice' => $pdf()])
        ->assertSessionHasErrors();

    expect(App\Models\MeterInvoice::where('user_id', $user->id)->pluck('service')->all())->toBe(['electricity']);
});

it('saves the date and time of a reading, and a reading without them gets the current moment', function () {
    $user = User::factory()->create();
    $this->travelTo(Carbon\Carbon::parse('2026-12-18 22:41:00'));

    $this->actingAs($user)->post(route('meters.store'), ['service' => 'gas', 'value' => 2650]);

    expect(MeterReading::first()->read_at->format('Y-m-d H:i'))->toBe('2026-12-18 22:41');
});

it('saves an electricity reading given as the total on the meter', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('meters.store'), ['service' => 'electricity', 'read_at' => '2026-12-10T21:15', 'value' => 420]);

    expect(MeterReading::first()->value)->toBe(420.0)
        ->and(MeterReading::first()->registers)->toBeNull();
});

it('saves an electricity reading as the sum of its registers and shows the cost so far', function () {
    $user = User::factory()->create();
    fakeMeterInvoice($user, 'electricity');

    $this->actingAs($user)->post(route('meters.store'), [
        'service' => 'electricity',
        'read_at' => '2026-12-10T21:15',
        'registers' => ['cheias' => 600, 'ponta' => 250, 'vazio' => 253],
    ])->assertRedirect(route('meters.index', ['tab' => 'electricity']));

    $reading = MeterReading::first();
    expect($reading->value)->toBe(1103.0)
        ->and($reading->read_at->format('Y-m-d H:i'))->toBe('2026-12-10 21:15')
        ->and($reading->registers)->toEqual(['cheias' => 600, 'ponta' => 250, 'vazio' => 253]);

    // 1103 - 1000 (last invoice) = 103 kWh in 20 days
    $this->actingAs($user)->get(route('meters.index'))
        ->assertOk()
        ->assertSee('103 kWh')
        ->assertSee(__('So far'));
});

it('uses an invoice reading as the new start point', function () {
    $user = User::factory()->create();
    foreach ([['2026-12-12T08:00', 1120, true], ['2026-12-16T19:30', 1123, false]] as [$at, $value, $invoice]) {
        $this->actingAs($user)->post(route('meters.store'), ['service' => 'water', 'read_at' => $at, 'value' => $value, 'invoice' => $invoice ? 1 : null]);
    }

    $overview = (new App\Meters\MeterOverview())->forService($user->id, 'water');
    expect($overview['start']['date'])->toBe('2026-12-12')
        ->and($overview['consumption'])->toEqual(3.0)
        ->and($overview['days'])->toBe(4);
});

it('does not let a user delete readings of another user', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $reading = MeterReading::create(['user_id' => $owner->id, 'service' => 'gas', 'read_at' => '2026-12-10 09:00', 'value' => 2650]);

    $this->actingAs($other)->delete(route('meters.destroy', $reading))->assertForbidden();
    expect(MeterReading::count())->toBe(1);
});

it('clears the readings of one meter and goes back to the estimate of the invoice', function () {
    $user = User::factory()->create();
    fakeMeterInvoice($user, 'water');
    $this->actingAs($user)->post(route('meters.store'), ['service' => 'water', 'read_at' => '2026-12-15T10:00', 'value' => 2014]);
    expect((new App\Meters\MeterOverview())->forService($user->id, 'water')['estimated'])->toBeFalse();

    $this->actingAs($user)->delete(route('meters.reset', 'water'))->assertRedirect(route('meters.index', ['tab' => 'water']));

    expect(MeterReading::count())->toBe(0)
        ->and((new App\Meters\MeterOverview())->forService($user->id, 'water')['estimated'])->toBeTrue();
});

it('warns about the red zone: electricity above the reduced VAT limit, water in the 3rd tier', function () {
    $user = User::factory()->create();
    $today = Carbon\CarbonImmutable::parse('2026-12-10');
    foreach (['electricity', 'water'] as $service) {
        fakeMeterInvoice($user, $service);
    }
    // 120 kWh in the first 20 days after the invoice of 20/11: ~180 kWh in the 30-day period, under 200
    $this->actingAs($user)->post(route('meters.store'), ['service' => 'electricity', 'read_at' => '2026-12-10T20:00', 'value' => 1000 + 120]);
    $e = (new App\Meters\MeterOverview($today))->forService($user->id, 'electricity');
    expect($e['limit']['status'])->toBe('near')->and($e['limit']['limit'])->toEqual(200);

    // 180 kWh in 20 days: ~270 kWh, 70 above the limit at 23%
    $this->actingAs($user)->post(route('meters.store'), ['service' => 'electricity', 'read_at' => '2026-12-10T21:00', 'value' => 1000 + 180]);
    $e = (new App\Meters\MeterOverview($today))->forService($user->id, 'electricity');
    expect($e['limit']['status'])->toBe('over')
        ->and($e['limit']['over'])->toEqual(70)
        ->and($e['limit']['extra'])->toBe(1.86); // 70 x 0,1561 x 17%

    // water: 20 m³ in 30 days after the invoice of 10/11 -> ~40,7 m³ in 61 days, above 30,5 (15 per 30 days)
    $this->actingAs($user)->post(route('meters.store'), ['service' => 'water', 'read_at' => '2026-12-10T08:00', 'value' => 2020]);
    $w = (new App\Meters\MeterOverview($today))->forService($user->id, 'water');
    expect($w['limit']['status'])->toBe('over')->and($w['limit']['limit'])->toEqual(30.5);

    // gas has no short-term threshold
    expect((new App\Meters\MeterOverview($today))->forService($user->id, 'gas')['limit'])->toBeNull();
});

it('keeps the pace when the meter is below the estimate the supplier billed', function () {
    $user = User::factory()->create();
    App\Models\MeterInvoice::create([
        'user_id' => $user->id, 'service' => 'gas', 'supplier' => 'cur', 'document' => 'TEST-GAS',
        'period_start' => '2026-11-05', 'period_end' => '2026-12-04', 'read_from' => '2026-11-04', 'read_on' => '2026-12-04',
        'start_value' => 2590, 'end_value' => 2638, 'conversion_factor' => 11.386345, 'total' => 62.02, 'estimated' => true,
    ]);
    App\Models\MeterReading::create(['user_id' => $user->id, 'service' => 'gas', 'read_at' => '2026-12-18 12:52', 'value' => 2635]);

    $g = (new App\Meters\MeterOverview(Carbon\CarbonImmutable::parse('2026-12-18')))->forService($user->id, 'gas');

    // 45 m³ in 44 days since the invoice's first reading; the 3 m³ billed ahead come off the next invoice
    expect($g['consumption'])->toEqual(0)
        ->and($g['billed_ahead'])->toEqual(3)
        ->and($g['projection']['consumption'])->toEqualWithDelta(14.386, 0.01);
});
