<?php

use App\Models\FinancialCategory;
use App\Models\MeterInvoice;
use App\Models\MeterReading;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\CategoryMonthlyService;
use App\Services\Push\MeterReadingNotifier;
use App\Services\Push\WebPush;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

function gasInvoiceFor(User $user, array $extra = []): MeterInvoice
{
    return MeterInvoice::create($extra + [
        'user_id' => $user->id, 'service' => 'gas', 'supplier' => 'cur', 'document' => 'TEST-GAS',
        'period_start' => '2026-11-05', 'period_end' => '2026-12-04', 'read_from' => '2026-11-04', 'read_on' => '2026-12-04',
        'start_value' => 2590, 'end_value' => 2638, 'conversion_factor' => 11.386345, 'total' => 62.02,
        'due_on' => '2026-12-22', 'estimated' => false,
    ]);
}

it('takes the meter bill debited in the month as the forecast of its category', function () {
    Carbon::setTestNow('2026-12-20 12:00');
    $user = User::factory()->create();
    $this->actingAs($user);
    $home = FinancialCategory::create(['name' => 'Casa', 'type' => 'expense', 'expected_total' => -40]);
    gasInvoiceFor($user);

    $this->patch(route('meters.category', 'gas'), ['category_id' => $home->id])->assertRedirect();
    expect($home->fresh()->meter_services)->toBe(['gas']);

    $row = fn (string $month) => collect(CategoryMonthlyService::build($month, 3)['groups']['expense'])->firstWhere('name', 'Casa');
    // December: the imported invoice is debited on 22/12
    expect($row('2026-12')->forecast)->toBe(62.02)->and($row('2026-12')->meter)->toBeTrue();
    // January: the invoice being filled in (05/12 to 04/01) is debited 18 days after it closes, like the last one
    expect($row('2027-01')->forecast)->toBeGreaterThan(0)
        // February: nothing known to be debited
        ->and($row('2027-02')->forecast)->toEqual(0.0);

    // the dashboard shows it as coming from the meters page, not as a typed field
    $html = view('dashboard.category-table', ['categoryTable' => CategoryMonthlyService::build('2026-12', 3), 'kpis' => App\Services\DashboardKpiService::for('2026-12', []), 'range' => 3])->render();
    expect($html)->toContain('fa-gauge')->toContain('62,02');

    // unlinked: back to the typed forecast
    $this->patch(route('meters.category', 'gas'), ['category_id' => null]);
    expect($row('2026-12')->forecast)->toBe(40.0)->and($row('2026-12')->meter)->toBeFalse();
    Carbon::setTestNow();
});

function meterPushDevice(): void
{
    Http::fake(['push.example.com/*' => Http::response('', 201)]);
    $device = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $ec = openssl_pkey_get_details($device)['ec'];
    PushSubscription::create([
        'endpoint' => 'https://push.example.com/send/meter',
        'p256dh' => WebPush::base64url("\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)),
        'auth' => WebPush::base64url(random_bytes(16)),
    ]);
}

it('asks for a reading once, halfway through the invoice, when nothing is off', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    meterPushDevice();
    gasInvoiceFor($user); // filling in 05/12 to 04/01: halfway on 20/12

    expect(MeterReadingNotifier::run(Carbon::parse('2026-12-19 09:05')))->toBe(0)
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-20 08:30')))->toBe(0) // before 9h
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-20 09:05')))->toBe(1)
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-21 09:05')))->toBe(0);
});

it('asks once a week while the consumption is above the usual', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    meterPushDevice();
    gasInvoiceFor($user); // 1,6 m³/day
    MeterReading::create(['user_id' => $user->id, 'service' => 'gas', 'read_at' => '2026-12-15 20:00', 'value' => 2663]); // 2,5 m³/day

    expect((new App\Meters\MeterOverview(\Carbon\CarbonImmutable::parse('2026-12-16')))->forService($user->id, 'gas')['pace']['above'])->toBeTrue()
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-16 09:05')))->toBe(0) // just read
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-22 09:05')))->toBe(1) // a week after the reading
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-23 09:05')))->toBe(0)
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-29 09:05')))->toBe(1);
});

it('asks on Monday, Wednesday and Friday while the forecast is in the red zone', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    meterPushDevice();
    MeterInvoice::create([
        'user_id' => $user->id, 'service' => 'electricity', 'supplier' => 'galp', 'document' => 'TEST-EL',
        'period_start' => '2026-10-21', 'period_end' => '2026-11-20', 'read_from' => '2026-10-20', 'read_on' => '2026-11-20',
        'start_value' => 810, 'end_value' => 1000, 'total' => 48.99, 'due_on' => '2026-12-10', 'estimated' => false,
    ]);
    // 100 kWh in 9 days: ~330 kWh forecast, the reduced VAT ends at 200
    MeterReading::create(['user_id' => $user->id, 'service' => 'electricity', 'read_at' => '2026-11-29 20:00', 'value' => 1100]);

    expect(MeterReadingNotifier::run(Carbon::parse('2026-11-30 09:05')))->toBe(1) // Monday
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-01 09:05')))->toBe(0) // Tuesday
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-02 09:05')))->toBe(1) // Wednesday
        ->and(MeterReadingNotifier::run(Carbon::parse('2026-12-04 09:05')))->toBe(1); // Friday
});
