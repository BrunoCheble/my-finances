<?php

namespace App\Services\Push;

use App\Meters\MeterOverview;
use App\Models\MeterInvoice;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Asks for a meter reading more often the further the consumption is from the usual (from 9h, at most one
 * push per meter and day; a reading saved counts as answered):
 * - red zone (the forecast goes past the reduced VAT / 3rd tier): Monday, Wednesday and Friday;
 * - above the usual (pace >= 20% over the last invoice): once a week;
 * - otherwise: once, halfway through the invoice;
 * - and when the last invoice was estimated, once in the supplier's reading window (send it to them too).
 * Only meters with an imported invoice. Safe to call many times, like PaymentReminderNotifier.
 */
class MeterReadingNotifier
{
    public const RED_DAYS = [Carbon::MONDAY, Carbon::WEDNESDAY, Carbon::FRIDAY];

    public static function run(?Carbon $now = null): int
    {
        $now ??= now();
        if ($now->hour < PaymentReminderNotifier::HOUR) {
            return 0;
        }
        $today = CarbonImmutable::parse($now->toDateString());

        $sent = 0;
        // the latest invoice of each user and meter
        $invoices = MeterInvoice::orderByDesc('read_on')->orderByDesc('id')->get()->unique(fn ($i) => "{$i->user_id}-{$i->service}");
        foreach ($invoices as $invoice) {
            $m = (new MeterOverview($today))->forService($invoice->user_id, $invoice->service);
            $push = $m['projection'] ? self::push($m, $invoice, $today) : null;
            if (! $push) {
                continue;
            }
            $sent += WebPush::sendToUser($invoice->user_id, $push + [
                'url' => route('meters.index', ['tab' => $invoice->service]),
                'tag' => "meter-{$invoice->service}",
            ]);
            $invoice->update(['reading_reminded_on' => $today->toDateString()]);
        }

        return $sent;
    }

    /** The push for today (title, body), or null. */
    private static function push(array $m, MeterInvoice $invoice, CarbonImmutable $today): ?array
    {
        $names = ['electricity' => __('Electricity'), 'gas' => __('Gas'), 'water' => __('Water')];
        $name = $names[$m['service']];
        $unit = $m['unit'];
        $num = fn ($v) => rtrim(rtrim(number_format($v, 1, ',', '.'), '0'), ',');

        // the last time it was asked or answered (a reading saved)
        $last = collect([$invoice->reading_reminded_on, $m['latest']['at'] ?? null])->filter()
            ->map(fn ($d) => CarbonImmutable::parse($d->toDateString()))->max();
        if ($last && $last->gte($today)) {
            return null;
        }
        $daysSince = $last ? (int) $last->diffInDays($today) : PHP_INT_MAX;
        $limit = $m['limit'];

        if ($limit && $limit['status'] === 'over') {
            if (! in_array($today->dayOfWeek, self::RED_DAYS, true)) {
                return null;
            }

            return ['title' => __(':name in the red zone', ['name' => $name]), 'body' => $limit['left_per_day']
                ? __('Forecast :forecast :unit, limit :limit: keep to :per_day :unit/day.', ['forecast' => $num($limit['used']), 'limit' => $num($limit['limit']), 'per_day' => $num($limit['left_per_day']), 'unit' => $unit])
                : __('Forecast :forecast :unit, limit :limit. Save a new reading.', ['forecast' => $num($limit['used']), 'limit' => $num($limit['limit']), 'unit' => $unit])];
        }
        if ($m['pace'] && $m['pace']['above']) {
            return $daysSince >= 7 ? [
                'title' => __(':name above the usual (+:percent%)', ['name' => $name, 'percent' => round($m['pace']['ratio'] * 100)]),
                'body' => __(':pace :unit/day, usually :usual. Save a new reading.', ['pace' => $num($m['pace']['per_day']), 'usual' => $num($m['pace']['usual']), 'unit' => $unit]),
            ] : null;
        }

        // the supplier estimated the last invoice: send them the reading in their window
        [$first, $lastDay] = config("meters.{$m['service']}.reading_window");
        if ($invoice->estimated && $today->day >= $first && $today->day <= $lastDay && (! $last || $last->lt($today->day($first)))) {
            return ['title' => $name,
                'body' => __('The last invoice was estimated: send the reading to the supplier until day :day.', ['day' => $lastDay])];
        }

        // once, halfway through the invoice
        $period = $m['projection']['period'];
        $half = $period->from->addDays(intdiv($period->days(), 2));
        if ($today->gte($half) && (! $last || $last->lt($half))) {
            return ['title' => __(':name: halfway through the invoice', ['name' => $name]), 'body' => __('Save a reading to see if you are within the usual.')];
        }

        return null;
    }
}
