<?php

namespace App\Http\Controllers;

use App\Meters\Invoices\InvalidMeterInvoice;
use App\Meters\Invoices\InvoiceChecker;
use App\Meters\Invoices\MeterInvoiceParser;
use App\Meters\MeterOverview;
use App\Meters\OfferComparison;
use App\Models\MeterInvoice;
use App\Statements\PdfTextExtractor;
use App\Models\FinancialCategory;
use App\Models\MeterReading;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MeterController extends Controller
{
    public function index(Request $request)
    {
        $overview = new MeterOverview();
        $meters = collect(MeterReading::SERVICES)->map(fn ($s) => $overview->forService($request->user()->id, $s));

        // "is this offer better?": the last invoice with the daily and kWh prices of another company
        $comparison = null;
        $offer = $request->validate([
            'offer_service' => ['nullable', Rule::in(['electricity', 'gas'])],
            'offer_name' => ['nullable', 'string', 'max:60'],
            'offer_day' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'offer_kwh' => ['nullable', 'numeric', 'min:0', 'max:10'],
        ]);
        if (isset($offer['offer_service'], $offer['offer_day'], $offer['offer_kwh'])) {
            $service = $offer['offer_service'];
            $comparison = (new OfferComparison())->compare($service, config("meters.{$service}"), $meters->firstWhere('service', $service)['invoice'], [
                'name' => $offer['offer_name'] ?: __('the offer'),
                'day' => (float) $offer['offer_day'],
                'kwh' => (float) $offer['offer_kwh'],
            ]);
        }

        $categories = FinancialCategory::where('type', '!=', 'income')->orderBy('name')->get(['id', 'name', 'meter_services']);

        return view('meters.index', ['meters' => $meters, 'comparison' => $comparison, 'categories' => $categories]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'service' => ['required', Rule::in(MeterReading::SERVICES)],
            'read_at' => ['nullable', 'date', 'before_or_equal:now'],
            // the total shown on the meter; electricity may instead be given by register (cheias, ponta, vazio)
            'value' => ['required_without:registers', 'nullable', 'numeric', 'min:0'],
            'registers' => ['nullable', 'array'],
            'registers.*' => ['required_with:registers', 'numeric', 'min:0'],
            'invoice' => ['nullable', 'boolean'],
        ]);

        // registers (smart electricity meter): the reading is their sum
        $registers = $data['service'] === 'electricity' && ! empty($data['registers']) ? array_map('floatval', $data['registers']) : null;
        $value = $registers ? array_sum($registers) : (float) $data['value'];

        MeterReading::create([
            'user_id' => $request->user()->id,
            'service' => $data['service'],
            // when it was filled in, unless another moment was given
            'read_at' => $data['read_at'] ?? now(),
            'value' => $value,
            'registers' => $registers,
            'invoice' => (bool) ($data['invoice'] ?? false),
        ]);

        return redirect()->route('meters.index', ['tab' => $data['service']])->with('success', __('Reading saved.'));
    }

    /** Import the last invoice (PDF) of one service: it becomes the start point of the estimate. */
    public function import(Request $request, PdfTextExtractor $extractor, MeterInvoiceParser $parser, InvoiceChecker $checker)
    {
        $data = $request->validate([
            'service' => ['required', Rule::in(MeterReading::SERVICES)],
            'invoice' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ]);
        $back = redirect()->route('meters.index', ['tab' => $data['service']]);

        $names = ['electricity' => __('Electricity'), 'gas' => __('Gas'), 'water' => __('Water')];
        try {
            $text = $extractor->extract($request->file('invoice')->getRealPath());
            $inv = $parser->parse($text);
        } catch (InvalidMeterInvoice $e) {
            $replace = $e->replace;
            if (isset($replace['service'])) {
                $replace['service'] = mb_strtolower($names[$replace['service']] ?? $replace['service']);
            }

            return $back->withErrors(__($e->getMessage(), $replace));
        } catch (\Throwable $e) {
            report($e);

            return $back->withErrors(__('Could not read this PDF.'));
        }
        if ($inv->service !== $data['service']) {
            return $back->withErrors(__('This is a :found invoice, not :expected.', [
                'found' => mb_strtolower($names[$inv->service]),
                'expected' => mb_strtolower($names[$data['service']]),
            ]));
        }

        // recalculated with the stored rules: a different total means some rule changed
        $check = $checker->check($inv, $text, config("meters.{$inv->service}"));

        MeterInvoice::updateOrCreate(
            ['user_id' => $request->user()->id, 'service' => $inv->service, 'document' => $inv->document],
            [
                'period_start' => $inv->periodStart, 'period_end' => $inv->periodEnd,
                'read_from' => $inv->readFrom, 'read_on' => $inv->readOn,
                'start_value' => $inv->startValue, 'end_value' => $inv->endValue,
                'registers' => $inv->registers, 'conversion_factor' => $inv->conversionFactor,
                'total' => $inv->total, 'due_on' => $inv->dueDate, 'estimated' => $inv->estimated, 'supplier' => $inv->supplier,
                'calculated_total' => $check['calculated'], 'check_status' => $check['status'], 'check_notes' => $check['notes'],
            ],
        );

        $back->with('success', __('Invoice imported: :from to :to, :total.', [
            'from' => date_format_custom($inv->periodStart), 'to' => date_format_custom($inv->periodEnd), 'total' => format_currency($inv->total),
        ]));
        if (in_array($check['status'], ['changed', 'new_supplier'], true)) {
            $back->withErrors(array_merge([__('The rules changed? Send this PDF to Claude to update them.')], array_map(fn ($n) => is_array($n) ? __($n[0], $n[1]) : __($n), $check['notes'])));
        }

        return $back;
    }

    /** The expense category where this meter's bill is debited: its forecast becomes the bill due in each month. */
    public function category(Request $request, string $service)
    {
        abort_unless(in_array($service, MeterReading::SERVICES, true), 404);
        $data = $request->validate(['category_id' => ['nullable', 'integer']]);

        // one category per meter (the user scope keeps it to the user's own categories)
        foreach (FinancialCategory::whereNotNull('meter_services')->get() as $category) {
            $category->update(['meter_services' => array_values(array_diff($category->meter_services ?? [], [$service])) ?: null]);
        }
        if ($data['category_id'] ?? null) {
            $category = FinancialCategory::findOrFail($data['category_id']);
            $category->update(['meter_services' => array_values(array_unique([...($category->meter_services ?? []), $service]))]);
        }

        return redirect()->route('meters.index', ['tab' => $service])->with('success', __('Debit category saved.'));
    }

    /** Clears the readings typed for one meter; the imported invoice stays, so its estimate comes back. */
    public function reset(Request $request, string $service)
    {
        abort_unless(in_array($service, MeterReading::SERVICES, true), 404);
        MeterReading::where('user_id', $request->user()->id)->where('service', $service)->delete();

        return redirect()->route('meters.index', ['tab' => $service])->with('success', __('Readings cleared.'));
    }

    public function destroy(Request $request, MeterReading $meterReading)
    {
        abort_unless($meterReading->user_id === $request->user()->id, 403);
        $meterReading->delete();

        return redirect()->route('meters.index', ['tab' => $meterReading->service])->with('success', __('Reading deleted.'));
    }
}
