<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    @php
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
                            @foreach (['Requested', 'Confirmed', 'Refused', 'Assigned to someone else', 'Waiting', 'Confirmation rate', 'Pool claims'] as $heading)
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
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['claims']) }}</td>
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
