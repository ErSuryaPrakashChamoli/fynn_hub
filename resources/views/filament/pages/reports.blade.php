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
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $columns[$column] }}</div>
                    <div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($totals[$column]) }}</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        @if ($column === 'disbursed')
                            {{ \Illuminate\Support\Number::currency($disbursedAmount, \App\Support\Tenancy\TenantContext::currency(), 'en_IN') }}
                        @elseif ($column !== 'received')
                            {{ $percent($totals[$column]) }} of received
                        @else
                            {{ number_format($totals['repeated']) }} with repeat submissions
                        @endif
                    </div>
                </div>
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
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pe-3 font-medium">{{ $heading === 'By source' ? 'Source' : 'Product' }}</th>
                                @foreach ($columns as $label)
                                    <th class="py-2 pe-3 text-end font-medium">{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="py-2 pe-3 whitespace-nowrap">{{ $row['name'] }}</td>
                                    @foreach (array_keys($columns) as $column)
                                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row[$column]) }}</td>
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
            <table class="w-full text-left text-sm">
                <thead class="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 pe-3 font-medium">Target</th>
                        <th class="py-2 pe-3 text-end font-medium">Queued</th>
                        <th class="py-2 pe-3 text-end font-medium">Delivered</th>
                        <th class="py-2 pe-3 text-end font-medium">Waiting</th>
                        <th class="py-2 pe-3 text-end font-medium">Rejected</th>
                        <th class="py-2 pe-3 text-end font-medium">Failed</th>
                        <th class="py-2 pe-3 text-end font-medium">Average attempts</th>
                        <th class="py-2 text-end font-medium">Success rate</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($deliveries as $row)
                        <tr>
                            <td class="py-2 pe-3">{{ \App\Enums\DeliveryTarget::tryFrom($row['target'])?->getLabel() ?? $row['target'] }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['total']) }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['delivered']) }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['waiting']) }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['rejected']) }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['failed']) }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ $row['average_attempts'] }}</td>
                            <td class="py-2 text-end tabular-nums">{{ $row['success_rate'] }}%</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
