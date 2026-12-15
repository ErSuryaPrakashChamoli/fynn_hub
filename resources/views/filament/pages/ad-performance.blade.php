<x-filament-panels::page>
    {{ $this->form }}

    @if ($totals->isNotEmpty())
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            @foreach ($totals as $total)
                <x-filament::section>
                    <div class="text-xs text-gray-500 dark:text-gray-400">Spend ({{ $total['currency'] }})</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ number_format($total['spend'], 2) }}</div>
                    <div class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        {{ number_format($total['leads']) }} leads · CPL {{ $total['cpl'] === null ? '—' : number_format($total['cpl'], 2) }}<br>
                        {{ number_format($total['qualified']) }} qualified · CPQL {{ $total['cpql'] === null ? '—' : number_format($total['cpql'], 2) }}
                    </div>
                </x-filament::section>
            @endforeach
        </div>
    @endif

    <x-filament::section heading="By campaign" :description="$period.' · a lead counts for the campaign of the submission that created it; qualified means it reached \'qualified\' in the LMS'">
        @if ($campaigns->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No spend in this period. Import a spend export or connect an ad account to the Meta Marketing API.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Campaign</th>
                            <th class="py-2 pe-3 font-medium">Ad account</th>
                            <th class="py-2 pe-3 text-end font-medium">Spend</th>
                            <th class="py-2 pe-3 text-end font-medium">Clicks</th>
                            <th class="py-2 pe-3 text-end font-medium">CTR</th>
                            <th class="py-2 pe-3 text-end font-medium">CPC</th>
                            <th class="py-2 pe-3 text-end font-medium">Leads (platform)</th>
                            <th class="py-2 pe-3 text-end font-medium">Leads</th>
                            <th class="py-2 pe-3 text-end font-medium">Qualified</th>
                            <th class="py-2 pe-3 text-end font-medium">CPL</th>
                            <th class="py-2 pe-3 text-end font-medium">CPQL</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($campaigns as $row)
                            <tr>
                                <td class="py-2 pe-3">
                                    <div>{{ $row['campaign'] }}</div>
                                    @if ($row['campaign_id'])
                                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $row['campaign_id'] }}</div>
                                    @endif
                                </td>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $row['account'] }} <span class="text-xs text-gray-500 dark:text-gray-400">· {{ $row['platform'] }}</span></td>
                                <td class="py-2 pe-3 text-end tabular-nums whitespace-nowrap">{{ $row['currency'] }} {{ number_format($row['spend'], 2) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['clicks']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ $row['ctr'] === null ? '—' : number_format($row['ctr'], 2).'%' }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ $row['cpc'] === null ? '—' : number_format($row['cpc'], 2) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['reported_leads']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['leads']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['qualified']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums font-medium">{{ $row['cpl'] === null ? '—' : number_format($row['cpl'], 2) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums font-medium">{{ $row['cpql'] === null ? '—' : number_format($row['cpql'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @isset($provenance)
        <x-report-provenance :sources="$provenance" />
    @endisset
</x-filament-panels::page>
