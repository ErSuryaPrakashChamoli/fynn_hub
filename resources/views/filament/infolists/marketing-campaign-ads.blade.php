@php
    $ads = $this->ads();
@endphp
@if ($ads->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No spend per ad in the campaign's days. Read spend from Meta, or import an export with ad set and ad columns.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="text-xs text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="py-2 pe-3 font-medium">Ad</th>
                    <th class="py-2 pe-3 font-medium">Ad set · campaign</th>
                    <th class="py-2 pe-3 text-end font-medium">Spend</th>
                    <th class="py-2 pe-3 text-end font-medium">Impressions</th>
                    <th class="py-2 pe-3 text-end font-medium">Clicks</th>
                    <th class="py-2 pe-3 text-end font-medium">CTR</th>
                    <th class="py-2 pe-3 text-end font-medium">CPC</th>
                    <th class="py-2 pe-3 text-end font-medium">Leads</th>
                    <th class="py-2 pe-3 text-end font-medium">Qualified</th>
                    <th class="py-2 pe-3 text-end font-medium">CPL</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($ads as $ad)
                    <tr>
                        <td class="py-2 pe-3">{{ $ad['ad'] }}</td>
                        <td class="py-2 pe-3">
                            <div>{{ $ad['ad_set'] ?? '—' }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $ad['campaign'] }} · {{ $ad['account'] }}</div>
                        </td>
                        <td class="py-2 pe-3 text-end tabular-nums whitespace-nowrap">{{ $ad['currency'] }} {{ number_format($ad['spend'], 2) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($ad['impressions']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($ad['clicks']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ $ad['ctr'] === null ? '—' : number_format($ad['ctr'], 2).'%' }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ $ad['cpc'] === null ? '—' : number_format($ad['cpc'], 2) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($ad['leads']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($ad['qualified']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums font-medium">{{ $ad['cpl'] === null ? '—' : number_format($ad['cpl'], 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
