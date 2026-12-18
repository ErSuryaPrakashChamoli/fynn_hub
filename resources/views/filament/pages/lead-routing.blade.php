<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    @php
        $currency = \App\Support\Tenancy\TenantContext::currency();
        $usedOutcomes = collect($outcomes)->filter(fn ($outcome) => $strategies->contains(fn (array $row): bool => ($row['outcomes'][$outcome->value] ?? 0) > 0))->values();
    @endphp

    <x-filament::section heading="Decisions" :description="$range.' · routing decisions made in this period, by strategy and what became of them'">
        @if ($strategies->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No routing decisions in this period.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Strategy</th>
                            <th class="py-2 pe-3 text-end font-medium">Decisions</th>
                            @foreach ($usedOutcomes as $outcome)
                                <th class="py-2 pe-3 text-end font-medium">{{ $outcome->getLabel() }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($strategies as $row)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $row['strategy'] }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['total']) }}</td>
                                @foreach ($usedOutcomes as $outcome)
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['outcomes'][$outcome->value] ?? 0) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="By employee" description="Assignments FynnHub asked the LMS for and what it answered, and leads claimed from pools">
        @if ($employees->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No assignments or claims in this period.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Employee</th>
                            @foreach (['Requested', 'Confirmed', 'Refused', 'Assigned to someone else', 'Waiting', 'Confirmation rate', 'Median time to confirm', 'Pool claims'] as $heading)
                                <th class="py-2 pe-3 text-end font-medium">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($employees as $row)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $row['employee'] }}</td>
                                @foreach (['requested', 'confirmed', 'refused', 'reassigned', 'waiting'] as $column)
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row[$column]) }}</td>
                                @endforeach
                                <td class="py-2 pe-3 text-end tabular-nums">{{ $row['confirmation_rate'] === null ? '—' : number_format($row['confirmation_rate'], 1).'%' }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ $row['median_minutes_to_confirm'] === null ? '—' : number_format($row['median_minutes_to_confirm'], 1).' min' }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['claims']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Capacity when leads were routed" description="From the lists of employees the LMS gave when FynnHub routed a lead in this period: how often each was listed, how often without room (away, or at the active-lead or daily limit), the average share of active-lead capacity in use, and the last figures reported">
        @if ($capacity['capped'])
            <p class="mb-3 text-sm text-gray-500 dark:text-gray-400">Only the latest {{ number_format($capacity['decisions']) }} routing decisions in this period are counted.</p>
        @endif

        @if ($capacity['rows']->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No lists of employees in this period.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Employee</th>
                            @foreach (['Listed', 'Without room', 'Average active-lead use', 'Active leads, last reported', 'Assigned that day, last reported', 'Last reported'] as $heading)
                                <th class="py-2 pe-3 text-end font-medium">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($capacity['rows'] as $row)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $row['employee'] }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['listed']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['without_room']) }} ({{ number_format($row['without_room_rate'], 1) }}%)</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ $row['average_use'] === null ? 'No limit' : number_format($row['average_use'], 1).'%' }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['active_leads']) }} of {{ $row['max_active_leads'] === null ? 'no limit' : number_format($row['max_active_leads']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['assigned_today']) }} of {{ $row['daily_limit'] === null ? 'no limit' : number_format($row['daily_limit']) }}</td>
                                <td class="py-2 pe-3 text-end whitespace-nowrap">{{ $row['reported_at']->format('d M Y, H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Sales outcomes by employee" description="Leads received in this period, by the employee the LMS has them with now, and how far they got">
        @if ($sales->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No leads received in this period are with an employee in the LMS.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Employee</th>
                            @foreach (['Leads', 'Qualified or later', 'Approved or later', 'Disbursed', 'Amount disbursed', 'Not interested / not eligible', 'Disbursal rate'] as $heading)
                                <th class="py-2 pe-3 text-end font-medium">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($sales as $row)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $row['employee'] }}</td>
                                @foreach (['leads', 'qualified', 'approved', 'disbursed'] as $column)
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row[$column]) }}</td>
                                @endforeach
                                <td class="py-2 pe-3 text-end tabular-nums">{{ \Illuminate\Support\Number::currency($row['disbursed_amount'], $currency, 'en_IN') }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['lost']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['disbursal_rate'], 1) }}%</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Pools" description="Pool entries opened in this period">
        <div class="grid grid-cols-2 gap-4 md:grid-cols-4 xl:grid-cols-7">
            @foreach ([['Opened', number_format($pools['opened'])], ['Claimed', number_format($pools['claimed'])], ['Expired', number_format($pools['expired'])], ['Withdrawn', number_format($pools['withdrawn'])], ['Still open', number_format($pools['open'])], ['Claim rate', $pools['claim_rate'] === null ? '—' : number_format($pools['claim_rate'], 1).'%'], ['Median time to claim', $pools['median_minutes_to_claim'] === null ? '—' : number_format($pools['median_minutes_to_claim'], 1).' min']] as [$label, $value])
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                    <div class="mt-1 text-xl font-semibold tabular-nums">{{ $value }}</div>
                </div>
            @endforeach
        </div>
    </x-filament::section>

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
