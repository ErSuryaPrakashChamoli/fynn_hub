<x-filament-panels::page>
    <x-report-print-styles />

    <div class="fi-report-filters">
        {{ $this->form }}
    </div>

    <p class="hidden text-sm print:block">{{ $range }}</p>

    @php
        $percent = fn (int $count): string => $totals['received'] === 0 ? '—' : number_format($count / $totals['received'] * 100, 1).'%';
    @endphp

    <x-filament::section heading="Lead funnel" :description="$range.' · stages count the leads received in this period'">
        <div class="grid grid-cols-2 gap-4 md:grid-cols-4 xl:grid-cols-6">
            @foreach (['received', 'delivered', 'assigned', 'processing', 'approved', 'disbursed'] as $column)
                <x-figure :label="$columns[$column]" :value="number_format($totals[$column])">
                    @if ($column === 'disbursed')
                        {{ \Illuminate\Support\Number::currency($disbursedAmount, \App\Support\Tenancy\TenantContext::currency(), 'en_IN') }}
                    @elseif ($column !== 'received')
                        {{ $percent($totals[$column]) }} of received
                    @else
                        {{ number_format($totals['repeated']) }} with repeat submissions
                    @endif
                </x-figure>
            @endforeach
        </div>
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            Not sent to the LMS: {{ number_format($totals['not_distributable']) }} by rule, {{ number_format($totals['duplicate_in_lms']) }} already in the LMS, {{ number_format($totals['held_for_review']) }} held for review.
            Waiting: {{ number_format($totals['pending']) }}. Rejected by the LMS: {{ number_format($totals['rejected']) }}. Delivery failed: {{ number_format($totals['failed']) }}.
        </p>
    </x-filament::section>

    @foreach (['By source' => $bySource, 'By loan product' => $byProduct] as $heading => $rows)
        <x-filament::section :heading="$heading">
            @if ($rows->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">No leads in this period.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="fh-table">
                        <thead>
                            <tr>
                                <th>{{ $heading === 'By source' ? 'Source' : 'Product' }}</th>
                                @foreach ($columns as $label)
                                    <th class="text-end">{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="whitespace-nowrap">{{ $row['name'] }}</td>
                                    @foreach (array_keys($columns) as $column)
                                        <td class="text-end tabular-nums">{{ number_format($row[$column]) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endforeach

    <x-filament::section heading="Delivery performance" description="Deliveries queued in this period, by target system">
        @if ($deliveries->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No deliveries in this period.</p>
        @else
            <table class="fh-table">
                <thead>
                    <tr>
                        <th>Target</th>
                        <th class="text-end">Queued</th>
                        <th class="text-end">Delivered</th>
                        <th class="text-end">Waiting</th>
                        <th class="text-end">Rejected</th>
                        <th class="text-end">Failed</th>
                        <th class="text-end">Average attempts</th>
                        <th class="text-end">Success rate</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($deliveries as $row)
                        <tr>
                            <td>{{ \App\Enums\DeliveryTarget::tryFrom($row['target'])?->getLabel() ?? $row['target'] }}</td>
                            <td class="text-end tabular-nums">{{ number_format($row['total']) }}</td>
                            <td class="text-end tabular-nums">{{ number_format($row['delivered']) }}</td>
                            <td class="text-end tabular-nums">{{ number_format($row['waiting']) }}</td>
                            <td class="text-end tabular-nums">{{ number_format($row['rejected']) }}</td>
                            <td class="text-end tabular-nums">{{ number_format($row['failed']) }}</td>
                            <td class="text-end tabular-nums">{{ $row['average_attempts'] }}</td>
                            <td class="text-end tabular-nums">{{ $row['success_rate'] }}%</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
