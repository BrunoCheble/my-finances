<x-app-layout>
    <x-slot name="header">
        <x-page-header :title="__('Meters')" :subtitle="__('From the last invoice, how much the next one will probably be.')" />
    </x-slot>

    @php
        $info = [
            'electricity' => ['icon' => 'bolt', 'name' => __('Electricity'), 'tone' => 'bg-amber-50 text-amber-600'],
            'gas' => ['icon' => 'fire-flame-simple', 'name' => __('Gas'), 'tone' => 'bg-orange-50 text-orange-600'],
            'water' => ['icon' => 'droplet', 'name' => __('Water'), 'tone' => 'bg-sky-50 text-sky-600'],
        ];
        $num = fn ($v) => rtrim(rtrim(number_format($v, 3, ',', '.'), '0'), ',');
        // the display labels the registers with OBIS codes (E-REDES: 1.8.1 vazio, 1.8.2 ponta, 1.8.3 cheias)
        $registerNames = ['vazio' => '1.8.1 · ' . __('Off-peak (vazio)'), 'ponta' => '1.8.2 · ' . __('Top (ponta)'), 'cheias' => '1.8.3 · ' . __('Peak (cheias)')];
        $tab = in_array(request('tab'), array_keys($info), true) ? request('tab') : null;
    @endphp

    <div class="mx-auto max-w-2xl space-y-4 px-4 py-6 sm:px-6"
        x-data="{ tab: @js($tab) ?? (localStorage.getItem('meters-tab') || 'electricity') }"
        x-init="$watch('tab', (t) => { try { localStorage.setItem('meters-tab', t) } catch (e) {} })">

        @if ($errors->any())
            <div class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">
                @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        {{-- one tab per meter, with its forecast --}}
        <div class="grid grid-cols-3 gap-2" role="tablist">
            @foreach ($meters as $m)
                @php $i = $info[$m['service']]; @endphp
                <button type="button" role="tab" class="card flex flex-col items-center gap-1 px-2 py-3 text-sm transition"
                    x-bind:class="tab === @js($m['service']) ? 'ring-2 ring-brand-500' : 'opacity-70 hover:opacity-100'"
                    x-bind:aria-selected="tab === @js($m['service'])" x-on:click="tab = @js($m['service'])">
                    <span class="flex h-8 w-8 items-center justify-center rounded-lg {{ $i['tone'] }}" aria-hidden="true"><i class="fa-solid fa-{{ $i['icon'] }}"></i></span>
                    <span class="font-medium text-slate-900">{{ $i['name'] }}</span>
                    @if ($m['projection'])
                        <span class="text-xs text-slate-500">{{ format_currency($m['projection']['bill']->total()) }}</span>
                    @endif
                </button>
            @endforeach
        </div>

        @foreach ($meters as $m)
            @php
                $s = $m['service'];
                $i = $info[$s];
            @endphp
            <section class="card p-4 sm:p-5" role="tabpanel" aria-labelledby="meter-{{ $s }}" x-show="tab === @js($s)" x-cloak
                x-data="{ reading: {{ $errors->any() && old('service') === $s ? 'true' : 'false' }}, details: false, compare: {{ request('offer_service') === $s ? 'true' : 'false' }} }">

                {{-- header: the invoice of this meter --}}
                <div class="flex items-center gap-3">
                    <div class="min-w-0 flex-1">
                        <h2 id="meter-{{ $s }}" class="font-semibold text-slate-900">{{ $i['name'] }}</h2>
                        <p class="truncate text-xs text-slate-500">
                            @if ($m['invoice'])
                                {{ __('Last invoice: :from – :to · :total', ['from' => date_format_custom($m['invoice']->period_start->toDateString()), 'to' => date_format_custom($m['invoice']->period_end->toDateString()), 'total' => format_currency($m['invoice']->total)]) }}
                            @else
                                {{ __('Import the last invoice of :name to start.', ['name' => mb_strtolower($i['name'])]) }}
                            @endif
                        </p>
                    </div>
                    <form method="POST" action="{{ route('meters.import') }}" enctype="multipart/form-data" x-data>
                        @csrf
                        <input type="hidden" name="service" value="{{ $s }}">
                        <input type="file" name="invoice" accept="application/pdf" class="hidden" x-ref="file" x-on:change="$el.form.submit()">
                        <x-button size="sm" variant="secondary" icon="file-import" type="button" x-on:click="$refs.file.click()">{{ __('Import invoice') }}</x-button>
                    </form>
                </div>

                {{-- the last invoice did not match the stored rules: something changed (prices, tiers, supplier) --}}
                @if ($m['invoice'] && in_array($m['invoice']->check_status, ['changed', 'new_supplier'], true))
                    <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800" role="status">
                        <p class="font-medium"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                            {{ __('The last invoice does not match the stored rules') }}@if ($m['invoice']->calculated_total) ({{ __('calculated :calc, invoice :real', ['calc' => format_currency($m['invoice']->calculated_total), 'real' => format_currency($m['invoice']->total)]) }})@endif.
                        </p>
                        @foreach ($m['invoice']->check_notes ?? [] as $note)
                            <p class="mt-0.5">{{ is_array($note) ? __($note[0], $note[1]) : __($note) }}</p>
                        @endforeach
                        <p class="mt-1">{{ __('The forecast may be off: send the PDF to Claude to update the rules.') }}</p>
                    </div>
                @endif

                @if ($m['reading_window']['open'])
                    <p class="mt-3"><x-badge color="green">{{ __('Send the reading today') }}</x-badge></p>
                @endif

                {{-- which invoice is being filled in, and how far into it we are --}}
                @if ($m['projection'])
                    @php
                        $p = $m['projection'];
                        $total = $p['period']->days();
                        $left = $total - $p['day'];
                    @endphp
                    <div class="mt-4 rounded-lg border border-slate-200 p-3">
                        <p class="text-sm font-medium text-slate-900">
                            {{ __('Filling in: invoice from :from to :to', ['from' => date_format_custom($p['period']->from->toDateString()), 'to' => date_format_custom($p['period']->to->toDateString())]) }}
                        </p>
                        <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $total }}" aria-valuenow="{{ $p['day'] }}">
                            <div class="h-full rounded-full bg-brand-500" style="width: {{ round($p['day'] / $total * 100) }}%"></div>
                        </div>
                        <p class="mt-1.5 text-xs text-slate-500">
                            {{ __('day :day of :total', ['day' => $p['day'], 'total' => $total]) }}
                            · {{ $left > 0 ? trans_choice(':count day left|:count days left', $left, ['count' => $left]) : __('closes today') }}
                            · {{ __('debit around :date', ['date' => date_format_custom($p['due']->toDateString())]) }}
                        </p>
                        {{-- the category of the debit: the month-end forecast of the dashboard takes this bill --}}
                        <form method="POST" action="{{ route('meters.category', $s) }}" class="mt-2 flex items-center gap-2 text-xs text-slate-500">
                            @csrf
                            @method('PATCH')
                            <label for="category-{{ $s }}">{{ __('Debited in') }}</label>
                            <select id="category-{{ $s }}" name="category_id" class="input w-auto py-1 text-xs" onchange="this.form.submit()">
                                <option value="">{{ __('no category') }}</option>
                                @foreach ($categories as $category)
                                    <option value="{{ $category->id }}" @selected(in_array($s, $category->meter_services ?? [], true))>{{ $category->name }}</option>
                                @endforeach
                            </select>
                        </form>
                    </div>
                @endif

                {{-- so far, forecast and limit side by side: days, consumption, money and the daily average --}}
                @if ($m['so_far'])
                    @php
                        $p = $m['projection'];
                        $l = $m['limit'];
                        $tone = $l ? ['ok' => 'text-emerald-700 bg-emerald-50', 'near' => 'text-amber-700 bg-amber-50', 'over' => 'text-rose-700 bg-rose-50'][$l['status']] : '';
                        $inv = $m['invoice'];
                        $cols = [];
                        if ($inv) {
                            // the last invoice, to see whether this one is out of the ordinary
                            $cols[] = ['title' => __('Previous'), 'days' => (int) $inv->period_start->diffInDays($inv->period_end) + 1, 'qty' => $inv->consumption(), 'money' => (float) $inv->total, 'approx' => (bool) $inv->estimated, 'class' => 'text-slate-500'];
                        }
                        $cols = [...$cols,
                            ['title' => __('So far'), 'days' => $m['days'], 'qty' => $m['consumption'], 'money' => $m['so_far']->total(), 'approx' => $m['estimated'], 'class' => ''],
                            ['title' => __('Forecast'), 'days' => $p['period']->days(), 'qty' => $p['consumption'], 'money' => $p['bill']->total(), 'approx' => true, 'class' => 'bg-brand-50 text-brand-700'],
                        ];
                        if ($l) {
                            $cols[] = ['title' => $l['label'] === 'reduced VAT' ? __('VAT 6% limit') : __('3rd tier limit'), 'days' => $p['period']->days(), 'qty' => $l['limit'], 'money' => $l['bill_at_limit'], 'approx' => true, 'class' => $tone];
                        }
                        $money = fn ($v, $approx) => ($approx ? '~' : '') . format_currency($v);
                        $qty = fn ($v, $approx) => ($approx ? '~' : '') . $num(round($v, 1)) . ' ' . $m['unit'];
                    @endphp
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-right text-sm">
                            <thead>
                                <tr class="text-xs">
                                    <th class="w-1/4"></th>
                                    @foreach ($cols as $c)
                                        <th scope="col" class="rounded-t-lg px-2 py-1.5 font-medium {{ $c['class'] ?: 'text-slate-500' }}">{{ $c['title'] }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr>
                                    <th scope="row" class="py-1.5 text-left text-xs font-normal text-slate-500">{{ __('Amount') }}</th>
                                    @foreach ($cols as $c)
                                        <td class="px-2 py-1.5 text-base font-semibold {{ $c['class'] ?: 'text-slate-900' }}">{{ $money($c['money'], false) }}</td>
                                    @endforeach
                                </tr>
                                <tr>
                                    <th scope="row" class="py-1.5 text-left text-xs font-normal text-slate-500">{{ __('Consumption') }}</th>
                                    @foreach ($cols as $c)
                                        <td class="px-2 py-1.5 text-slate-700">{{ $qty($c['qty'], $c['approx']) }}</td>
                                    @endforeach
                                </tr>
                                <tr>
                                    <th scope="row" class="py-1.5 text-left text-xs font-normal text-slate-500">{{ __('Days') }}</th>
                                    @foreach ($cols as $c)
                                        <td class="px-2 py-1.5 text-slate-700">{{ $c['days'] }}</td>
                                    @endforeach
                                </tr>
                                <tr>
                                    <th scope="row" class="py-1.5 text-left text-xs font-normal text-slate-500">{{ __('Per day') }}</th>
                                    @foreach ($cols as $c)
                                        <td class="px-2 py-1.5 text-slate-700">
                                            {{ format_currency($c['money'] / max(1, $c['days'])) }}
                                            <span class="block text-xs text-slate-500">{{ $num(round($c['qty'] / max(1, $c['days']), 1)) }} {{ $m['unit'] }}</span>
                                        </td>
                                    @endforeach
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-2 text-xs text-slate-500">
                        {{ __('since :date', ['date' => date_format_custom($m['start']['date'])]) }}
                        @if ($m['estimated'])
                            · <span class="text-amber-700">{{ __('estimate from the last invoice') }}</span>
                        @else
                            · {{ __('reading of :date', ['date' => $m['latest']['at']->format('d/m H:i')]) }}
                        @endif
                    </p>
                    @if ($m['pace'] && $m['pace']['above'])
                        <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800">
                            <i class="fa-solid fa-arrow-trend-up" aria-hidden="true"></i>
                            {{ __('Above the usual (+:percent%): :pace :unit/day, the last invoice was :usual.', ['percent' => round($m['pace']['ratio'] * 100), 'pace' => $num(round($m['pace']['per_day'], 1)), 'usual' => $num(round($m['pace']['usual'], 1)), 'unit' => $m['unit']]) }}
                        </p>
                    @endif
                    @if ($m['billed_ahead'])
                        {{-- the supplier estimated more than the meter shows: that part was already paid --}}
                        <p class="mt-1 text-xs text-amber-700">
                            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                            {{ __('The last invoice estimated :value :unit, the meter shows less: :ahead :unit already paid, discounted from the next ones.', ['value' => $num($m['start']['value']), 'unit' => $m['unit'], 'ahead' => $num($m['billed_ahead'])]) }}
                        </p>
                    @endif

                    {{-- red zone: one line saying where the forecast stands against the limit --}}
                    @if ($l)
                        <div class="mt-3 rounded-lg px-3 py-2 text-xs {{ $tone }}">
                            @if ($l['status'] === 'over')
                                <p class="font-medium"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                    {{ $l['label'] === 'reduced VAT'
                                        ? __('Red zone: ~:over :unit will pay 23% VAT (+:extra).', ['over' => $num(round($l['over'], 1)), 'unit' => $m['unit'], 'extra' => format_currency($l['extra'])])
                                        : __('Red zone: ~:over :unit in the 3rd tier, about twice the price (+:extra).', ['over' => $num(round($l['over'], 1)), 'unit' => $m['unit'], 'extra' => format_currency($l['extra'])]) }}
                                </p>
                            @elseif ($l['status'] === 'near')
                                <p class="font-medium">{{ __('Close to the limit at this pace.') }}</p>
                            @endif
                            @if ($l['left'] && $l['days_left'] > 0)
                                <p><i class="fa-solid fa-hand" aria-hidden="true"></i>
                                    {{ __('Avoid using more than :left :unit until :date (~:per_day :unit/day).', ['left' => $num(round($l['left'], 1)), 'unit' => $m['unit'], 'date' => $l['until']->format('d/m'), 'per_day' => $num(round($l['left_per_day'], 1))]) }}
                                </p>
                            @elseif (! $l['left'] && ! $m['estimated'])
                                <p class="font-medium">{{ __('The limit was already reached in this invoice.') }}</p>
                            @endif
                        </div>
                    @endif
                @endif

                {{-- actions --}}
                <div class="mt-4 flex items-center gap-2 border-t border-slate-100 pt-3">
                    <x-button size="sm" variant="secondary" icon="pen" type="button" x-on:click="reading = !reading; details = false; compare = false">{{ __('Save reading') }}</x-button>
                    @if ($m['readings']->isNotEmpty())
                        <form method="POST" action="{{ route('meters.reset', $s) }}" onsubmit="return confirm(@js(__('Clear the readings you typed for this meter? The invoice stays.')))">
                            @csrf
                            @method('DELETE')
                            <x-button size="sm" variant="secondary" icon="eraser" type="submit">{{ __('Clear') }}</x-button>
                        </form>
                    @endif
                    @if (in_array($s, ['electricity', 'gas'], true) && $m['invoice'])
                        <x-button size="sm" variant="secondary" icon="scale-balanced" type="button" x-on:click="compare = !compare; reading = false; details = false">{{ __('Compare offer') }}</x-button>
                    @endif
                    <button type="button" class="ml-auto text-xs font-medium text-slate-500 hover:text-slate-800" x-on:click="details = !details; reading = false; compare = false"
                        x-text="details ? @js(__('Hide details')) : @js(__('Details'))">{{ __('Details') }}</button>
                </div>

                {{-- new reading: date and time are now, unless changed --}}
                <form method="POST" action="{{ route('meters.store') }}" class="mt-3 space-y-3" x-show="reading" x-cloak x-data="{ byRegister: false }">
                    @csrf
                    <input type="hidden" name="service" value="{{ $s }}">
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div class="col-span-2 sm:col-span-1">
                            <x-input-label for="at-{{ $s }}" :value="__('Date and time')" />
                            <x-text-input id="at-{{ $s }}" name="read_at" type="datetime-local" class="mt-1 w-full"
                                x-init="$el.value = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16)" />
                        </div>
                        <div class="col-span-2 sm:col-span-3" x-show="!byRegister">
                            <x-input-label for="value-{{ $s }}" :value="__('Total on the meter (:unit)', ['unit' => $m['unit']])" />
                            <x-text-input id="value-{{ $s }}" name="value" type="number" step="0.001" min="0" inputmode="decimal" class="mt-1 w-full"
                                x-bind:required="!byRegister" x-bind:disabled="byRegister"
                                placeholder="{{ $m['start'] ? __('last: :value', ['value' => $num($m['latest']['value'] ?? $m['start']['value'])]) : '' }}" />
                        </div>
                        @if ($s === 'electricity')
                            {{-- some displays cycle through 1.8.1, 1.8.2 and 1.8.3 instead of a total (1.8.0) --}}
                            @foreach ($registerNames as $key => $label)
                                <div x-show="byRegister" x-cloak>
                                    <x-input-label for="reg-{{ $key }}" :value="$label" />
                                    <x-text-input id="reg-{{ $key }}" name="registers[{{ $key }}]" type="number" step="1" min="0" inputmode="numeric" class="mt-1 w-full"
                                        x-bind:required="byRegister" x-bind:disabled="!byRegister"
                                        placeholder="{{ $num(($m['latest']['registers'] ?? $m['invoice']?->registers ?? [])[$key] ?? 0) }}" />
                                </div>
                            @endforeach
                        @endif
                    </div>
                    <p class="text-xs text-slate-500">{{ __('Type the number the meter shows: the consumption since the last invoice is calculated for you.') }}</p>
                    @if ($s === 'electricity')
                        <button type="button" class="text-xs font-medium text-slate-500 underline hover:text-slate-800" x-on:click="byRegister = !byRegister"
                            x-text="byRegister ? @js(__('The meter shows a total (1.8.0)')) : @js(__('The meter shows 1.8.1, 1.8.2 and 1.8.3'))"></button>
                    @endif
                    <x-primary-button class="w-full justify-center">{{ __('Save') }}</x-primary-button>
                </form>

                {{-- compare an offer of another company (electricity and gas: water has one supplier) --}}
                @if (in_array($s, ['electricity', 'gas'], true) && $m['invoice'])
                    @php
                        $now = App\Meters\OfferComparison::currentPrices($s, App\Meters\MeterOverview::tariffOn(config("meters.{$s}.versions"), now()->toDateString()));
                        $cmp = $comparison && request('offer_service') === $s ? $comparison : null;
                    @endphp
                    <form method="GET" action="{{ route('meters.index') }}" class="mt-3 space-y-3 rounded-lg border border-slate-200 p-3" x-show="compare" x-cloak>
                        <input type="hidden" name="tab" value="{{ $s }}">
                        <input type="hidden" name="offer_service" value="{{ $s }}">
                        <p class="text-xs text-slate-500">{{ __('Type the prices of the offer (without VAT). Taxes and network tariffs are the same with any company.') }}</p>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div>
                                <x-input-label for="offer-name-{{ $s }}" :value="__('Company')" />
                                <x-text-input id="offer-name-{{ $s }}" name="offer_name" class="mt-1 w-full" :value="request('offer_service') === $s ? request('offer_name') : ''" placeholder="{{ __('e.g. EDP') }}" maxlength="60" />
                            </div>
                            <div>
                                <x-input-label for="offer-day-{{ $s }}" :value="__('Per day (€/day)')" />
                                <x-text-input id="offer-day-{{ $s }}" name="offer_day" type="number" step="0.000001" min="0" inputmode="decimal" class="mt-1 w-full" required
                                    :value="request('offer_service') === $s ? request('offer_day') : ''" placeholder="{{ __('now: :price', ['price' => str_replace('.', ',', $now['day'])]) }}" />
                            </div>
                            <div>
                                <x-input-label for="offer-kwh-{{ $s }}" :value="__('Per kWh (€/kWh)')" />
                                <x-text-input id="offer-kwh-{{ $s }}" name="offer_kwh" type="number" step="0.000001" min="0" inputmode="decimal" class="mt-1 w-full" required
                                    :value="request('offer_service') === $s ? request('offer_kwh') : ''" placeholder="{{ __('now: :price', ['price' => str_replace('.', ',', $now['kwh'])]) }}" />
                            </div>
                        </div>
                        <x-primary-button class="w-full justify-center">{{ __('Compare') }}</x-primary-button>

                        @if ($cmp)
                            @php $better = $cmp['difference'] < 0; @endphp
                            <div class="rounded-lg p-3 text-sm {{ $better ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800' }}" role="status">
                                <p class="font-medium">
                                    {{ $better
                                        ? __('With :name you would save :amount per invoice (~:year per year).', ['name' => $cmp['name'], 'amount' => format_currency(-$cmp['difference']), 'year' => format_currency(-$cmp['per_year'])])
                                        : __('With :name you would pay :amount more per invoice (~:year per year).', ['name' => $cmp['name'], 'amount' => format_currency($cmp['difference']), 'year' => format_currency($cmp['per_year'])]) }}
                                </p>
                                <p class="mt-1 text-xs">
                                    {{ __('Your invoice from :from to :to (:consumption :unit): :current now, :offer with :name.', [
                                        'from' => date_format_custom($cmp['period']->from->toDateString()), 'to' => date_format_custom($cmp['period']->to->toDateString()),
                                        'consumption' => $num(round($cmp['consumption'], 1)), 'unit' => $m['unit'],
                                        'current' => format_currency($cmp['current']->total()), 'offer' => format_currency($cmp['offer']->total()), 'name' => $cmp['name'],
                                    ]) }}
                                </p>
                            </div>
                        @endif
                    </form>
                @endif

                {{-- details (only when asked) --}}
                <div class="mt-3 space-y-3 text-xs text-slate-600" x-show="details" x-cloak>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                        <dt class="text-slate-400">{{ __('Supplier') }}</dt>
                        <dd>{{ $m['supplier'] }}</dd>
                        @if ($m['start'])
                            <dt class="text-slate-400">{{ __('Start') }}</dt>
                            <dd>
                                {{ date_format_custom($m['start']['date']) }} · {{ $num($m['start']['value']) }} {{ $m['unit'] }}
                                @if ($m['start']['estimated'])<span class="text-amber-700">({{ __('estimated by the supplier') }})</span>@endif
                            </dd>
                        @endif
                        @if ($m['invoice'])
                            <dt class="text-slate-400">{{ __('Imported on') }}</dt>
                            <dd>{{ $m['invoice']->updated_at->format('d/m/Y H:i') }}</dd>
                        @endif
                        <dt class="text-slate-400">{{ __('Per day') }}</dt>
                        <dd>{{ $num(round($m['per_day'], 2)) }} {{ $m['unit'] }}</dd>
                        <dt class="text-slate-400">{{ __('Send reading') }}</dt>
                        <dd>{{ __('day :from to :to of each month', ['from' => $m['reading_window']['first'], 'to' => $m['reading_window']['last']]) }}</dd>
                    </dl>

                    @if ($m['projection'])
                        @php $bill = $m['projection']['bill']; @endphp
                        <div>
                            <p class="mb-1 font-medium text-slate-700">
                                {{ __('Forecast :from – :to', ['from' => date_format_custom($m['projection']['period']->from->toDateString()), 'to' => date_format_custom($m['projection']['period']->to->toDateString())]) }}
                                · ~{{ $num($m['projection']['consumption']) }} {{ $m['unit'] }}
                            </p>
                            @if ($bill->approximate)
                                <p class="mb-1 text-amber-700">{{ __('Approximate: the consumption reaches a tier whose price is not on the invoices yet.') }}</p>
                            @endif
                            <table class="w-full">
                                <tbody class="divide-y divide-slate-100">
                                    @foreach ($bill->lines as $line)
                                        <tr>
                                            <td class="py-1 pr-2">{{ $line->description }}</td>
                                            <td class="py-1 text-right whitespace-nowrap text-slate-900">{{ format_currency($line->amount) }}</td>
                                        </tr>
                                    @endforeach
                                    <tr>
                                        <td class="py-1 pr-2">{{ __('VAT') }}</td>
                                        <td class="py-1 text-right text-slate-900">{{ format_currency($bill->vatTotal()) }}</td>
                                    </tr>
                                    <tr class="font-semibold text-slate-900">
                                        <td class="py-1">{{ __('Total') }}</td>
                                        <td class="py-1 text-right">{{ format_currency($bill->total()) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    @endif

                    @if ($m['readings']->isNotEmpty())
                        <div>
                            <p class="mb-1 font-medium text-slate-700">{{ __('Readings') }}</p>
                            <ul class="divide-y divide-slate-100">
                                @foreach ($m['readings'] as $r)
                                    <li class="flex items-center gap-2 py-1">
                                        <span class="w-28 shrink-0 text-slate-400">{{ $r->read_at->format('d/m/Y H:i') }}</span>
                                        <span class="flex-1 text-slate-900">{{ $num($r->value) }} {{ $m['unit'] }}</span>
                                        <form method="POST" action="{{ route('meters.destroy', $r) }}" onsubmit="return confirm(@js(__('Delete this reading?')))">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="rounded p-1 text-slate-400 hover:bg-rose-50 hover:text-rose-600" aria-label="{{ __('Delete') }}">
                                                <i class="fa-solid fa-trash text-xs" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </section>
        @endforeach
    </div>
</x-app-layout>
