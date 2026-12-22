<x-filament-panels::page>
    {{ $this->form }}

    @if ($totals->isNotEmpty())
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            @foreach ($totals as $total)
                <x-filament::section compact>
                    <x-figure :label="'Spend ('.$total['currency'].')'" :value="number_format($total['spend'], 2)" :boxed="false">
                        {{ number_format($total['leads']) }} leads · CPL {{ $total['cpl'] === null ? '—' : number_format($total['cpl'], 2) }}<br>
                        {{ number_format($total['qualified']) }} qualified · CPQL {{ $total['cpql'] === null ? '—' : number_format($total['cpql'], 2) }}
                    </x-figure>
                </x-filament::section>
            @endforeach
        </div>
    @endif

    <x-filament::section heading="By campaign" :description="$period.' · a lead counts for the campaign of the submission that created it; qualified means it reached \'qualified\' in the LMS'">
        @if ($campaigns->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No spend in this period. Import a spend export or connect an ad account to the Meta Marketing API.</p>
        @else
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Campaign</th>
                            <th>Ad account</th>
                            <th class="text-end">Spend</th>
                            <th class="text-end">Clicks</th>
                            <th class="text-end">CTR</th>
                            <th class="text-end">CPC</th>
                            <th class="text-end">Leads (platform)</th>
                            <th class="text-end">Leads</th>
                            <th class="text-end">Qualified</th>
                            <th class="text-end">CPL</th>
                            <th class="text-end">CPQL</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($campaigns as $row)
                            <tr>
                                <td>
                                    <div>{{ $row['campaign'] }}</div>
                                    @if ($row['campaign_id'])
                                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $row['campaign_id'] }}</div>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap">{{ $row['account'] }} <span class="text-xs text-gray-500 dark:text-gray-400">· {{ $row['platform'] }}</span></td>
                                <td class="text-end tabular-nums whitespace-nowrap">{{ $row['currency'] }} {{ number_format($row['spend'], 2) }}</td>
                                <td class="text-end tabular-nums">{{ number_format($row['clicks']) }}</td>
                                <td class="text-end tabular-nums">{{ $row['ctr'] === null ? '—' : number_format($row['ctr'], 2).'%' }}</td>
                                <td class="text-end tabular-nums">{{ $row['cpc'] === null ? '—' : number_format($row['cpc'], 2) }}</td>
                                <td class="text-end tabular-nums">{{ number_format($row['reported_leads']) }}</td>
                                <td class="text-end tabular-nums">{{ number_format($row['leads']) }}</td>
                                <td class="text-end tabular-nums">{{ number_format($row['qualified']) }}</td>
                                <td class="text-end tabular-nums font-medium">{{ $row['cpl'] === null ? '—' : number_format($row['cpl'], 2) }}</td>
                                <td class="text-end tabular-nums font-medium">{{ $row['cpql'] === null ? '—' : number_format($row['cpql'], 2) }}</td>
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
