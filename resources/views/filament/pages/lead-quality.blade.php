<x-filament-panels::page>
    <x-report-print-styles />

    <div class="fi-report-filters">
        {{ $this->form }}
    </div>

    @foreach (['By source' => [$bySource, 'Source', $range.' · leads received in this period, with what the LMS and reviewers made of them'], 'By quality score' => [$byBand, 'Score band', 'If the score works, higher bands qualify, get approved and disburse more often']] as $heading => [$rows, $groupLabel, $description])
        <x-filament::section :heading="$heading" :description="$description">
            @if ($rows->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">No leads in this period.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pe-3 font-medium">{{ $groupLabel }}</th>
                                <th class="py-2 pe-3 text-end font-medium">Leads</th>
                                <th class="py-2 pe-3 text-end font-medium">Average score</th>
                                @foreach ($rates as $label)
                                    <th class="py-2 pe-3 text-end font-medium">{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="py-2 pe-3 whitespace-nowrap">{{ $row['group'] }}</td>
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['leads']) }}</td>
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ $row['average_score'] === null ? '—' : number_format($row['average_score'], 1) }}</td>
                                    @foreach (array_keys($rates) as $rate)
                                        <td class="py-2 pe-3 text-end tabular-nums">
                                            {{ number_format($row[$rate.'_rate'], 1) }}%
                                            <span class="text-xs text-gray-500 dark:text-gray-400">({{ number_format($row[$rate]) }})</span>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endforeach

    <x-filament::section heading="How the score is calculated" collapsible collapsed>
        <ul class="grid gap-1 text-sm md:grid-cols-2">
            @foreach ($factors as [$label, $points])
                <li class="flex justify-between gap-4 border-b border-gray-100 py-1 dark:border-white/5">
                    <span>{{ $label }}</span>
                    <span class="tabular-nums {{ $points < 0 ? 'text-danger-600' : '' }}">{{ $points > 0 ? '+' : '' }}{{ $points }}</span>
                </li>
            @endforeach
        </ul>
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Scored when the lead arrives and again when a repeat submission, a correction or a consent change adds information. Organization settings can hold leads below a score for review.</p>
    </x-filament::section>

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
