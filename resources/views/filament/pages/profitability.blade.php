<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    @php
        $money = fn (float $amount): string => \Illuminate\Support\Number::currency($amount, $report['currency'], 'en_IN');
        $hours = fn (int $minutes): string => \App\Models\TimeEntry::duration($minutes);
        $rate = fn (?float $value): string => $value === null ? '—' : number_format($value, 1).'%';
        $cell = 'text-end tabular-nums whitespace-nowrap';
    @endphp

    <x-filament::section :heading="$month" :description="'In '.$report['currency'].'. Revenue is invoiced amounts before tax; cost is the team\'s time at each member\'s rate plus expenses less tax claimed back.'">
        @if ($report['rows']->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No {{ strtolower($label) }}s to show.</p>
        @else
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>{{ $label }}</th>
                            <th class="text-end">Revenue</th>
                            <th class="text-end">Hours</th>
                            <th class="text-end">Cost of time</th>
                            <th class="text-end">Expenses</th>
                            <th class="text-end">Margin</th>
                            <th class="text-end">Margin %</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report['rows'] as $row)
                            <tr>
                                <td class="whitespace-nowrap font-medium">{{ $row['workspace'] }}</td>
                                <td class="{{ $cell }}">{{ $money($row['revenue']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($row['minutes']) }}@if ($row['uncosted_minutes'] > 0) <span class="text-warning-600" title="Hours logged without a cost rate">({{ $hours($row['uncosted_minutes']) }} not costed)</span>@endif</td>
                                <td class="{{ $cell }}">{{ $money($row['time_cost']) }}</td>
                                <td class="{{ $cell }}">{{ $money($row['expenses']) }}</td>
                                <td class="{{ $cell }} {{ $row['margin'] < 0 ? 'text-danger-600' : '' }}">{{ $money($row['margin']) }}</td>
                                <td class="{{ $cell }}">{{ $rate($row['margin_rate']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td>All {{ strtolower($label) }}s</td>
                            <td class="{{ $cell }}">{{ $money($report['totals']['revenue']) }}</td>
                            <td class="{{ $cell }}">{{ $hours($report['totals']['minutes']) }}</td>
                            <td class="{{ $cell }}">{{ $money($report['totals']['time_cost']) }}</td>
                            <td class="{{ $cell }}">{{ $money($report['totals']['expenses']) }}</td>
                            <td class="{{ $cell }} {{ $report['totals']['margin'] < 0 ? 'text-danger-600' : '' }}">{{ $money($report['totals']['margin']) }}</td>
                            <td class="{{ $cell }}">{{ $rate($report['totals']['margin_rate']) }}</td>
                        </tr>
                        @if ($report['overhead'] !== null)
                            <tr class="font-normal">
                                <td>Overhead (no {{ strtolower($label) }})</td>
                                <td class="{{ $cell }}">—</td>
                                <td class="{{ $cell }}">{{ $hours($report['overhead']['minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $money($report['overhead']['time_cost']) }}</td>
                                <td class="{{ $cell }}">{{ $money($report['overhead']['expenses']) }}</td>
                                <td class="{{ $cell }}"></td>
                                <td class="{{ $cell }}"></td>
                            </tr>
                            <tr>
                                <td>Left after overhead</td>
                                <td colspan="4"></td>
                                <td class="{{ $cell }} {{ $report['net'] < 0 ? 'text-danger-600' : '' }}">{{ $money($report['net']) }}</td>
                                <td></td>
                            </tr>
                        @endif
                    </tfoot>
                </table>
            </div>
        @endif

        @if ($report['other_currencies']['invoices'] > 0 || $report['other_currencies']['expenses'] > 0)
            <p class="mt-3 text-sm text-warning-600">Not included, being in another currency: {{ $report['other_currencies']['invoices'] }} invoice(s) and {{ $report['other_currencies']['expenses'] }} expense(s).</p>
        @endif
        @if ($report['totals']['uncosted_minutes'] > 0 || ($report['overhead']['uncosted_minutes'] ?? 0) > 0)
            <p class="mt-1 text-sm text-warning-600">Some time was logged by members without a cost rate, so the cost of time is understated. Set rates under Team costs and capacity.</p>
        @endif
    </x-filament::section>

    <x-filament::section heading="By service" :description="$month.'. Retainers and lines billed against an agreement count for its service; so does time on its deliverables and expenses recorded for it.'">
        @if ($services['rows']->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">Nothing invoiced, logged or spent for {{ strtolower($label) }}s this month.</p>
        @else
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Service</th>
                            <th class="text-end">Revenue</th>
                            <th class="text-end">Hours</th>
                            <th class="text-end">Cost of time</th>
                            <th class="text-end">Expenses</th>
                            <th class="text-end">Margin</th>
                            <th class="text-end">Margin %</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($services['rows'] as $row)
                            <tr>
                                <td class="font-medium">{{ $row['service'] }}</td>
                                <td class="{{ $cell }}">{{ $money($row['revenue']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($row['minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $money($row['time_cost']) }}</td>
                                <td class="{{ $cell }}">{{ $money($row['expenses']) }}</td>
                                <td class="{{ $cell }} {{ $row['margin'] < 0 ? 'text-danger-600' : '' }}">{{ $money($row['margin']) }}</td>
                                <td class="{{ $cell }}">{{ $rate($row['margin_rate']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Projects to date" description="What each project has earned from its milestone invoices and cost in time and expenses recorded for it, since it began.">
        @if ($projects['rows']->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No projects.</p>
        @else
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Project</th>
                            <th>{{ $label }}</th>
                            <th>Status</th>
                            <th class="text-end">Budget</th>
                            <th class="text-end">Invoiced</th>
                            <th class="text-end">Hours</th>
                            <th class="text-end">Cost</th>
                            <th class="text-end">Margin</th>
                            <th class="text-end">Margin %</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($projects['rows'] as $row)
                            <tr>
                                <td class="font-medium">{{ $row['project'] }}</td>
                                <td class="whitespace-nowrap">{{ $row['workspace'] }}</td>
                                <td class="whitespace-nowrap">{{ $row['status']->getLabel() }}</td>
                                <td class="{{ $cell }}">{{ $row['budget'] === null ? '—' : \Illuminate\Support\Number::currency($row['budget'], $row['budget_currency'], 'en_IN') }}</td>
                                <td class="{{ $cell }}">{{ $money($row['revenue']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($row['minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $money($row['time_cost'] + $row['expenses']) }}</td>
                                <td class="{{ $cell }} {{ $row['margin'] < 0 ? 'text-danger-600' : '' }}">{{ $money($row['margin']) }}</td>
                                <td class="{{ $cell }}">{{ $rate($row['margin_rate']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
