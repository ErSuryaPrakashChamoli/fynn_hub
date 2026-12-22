@php
    $ads = $this->ads();
@endphp
@if ($ads->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No spend per ad in the campaign's days. Read spend from Meta, or import an export with ad set and ad columns.</p>
@else
    <div class="overflow-x-auto">
        <table class="fh-table">
            <thead>
                <tr>
                    <th>Ad</th>
                    <th>Ad set · campaign</th>
                    <th class="text-end">Spend</th>
                    <th class="text-end">Impressions</th>
                    <th class="text-end">Clicks</th>
                    <th class="text-end">CTR</th>
                    <th class="text-end">CPC</th>
                    <th class="text-end">Leads</th>
                    <th class="text-end">Qualified</th>
                    <th class="text-end">CPL</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($ads as $ad)
                    <tr>
                        <td>{{ $ad['ad'] }}</td>
                        <td>
                            <div>{{ $ad['ad_set'] ?? '—' }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $ad['campaign'] }} · {{ $ad['account'] }}</div>
                        </td>
                        <td class="text-end tabular-nums whitespace-nowrap">{{ $ad['currency'] }} {{ number_format($ad['spend'], 2) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($ad['impressions']) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($ad['clicks']) }}</td>
                        <td class="text-end tabular-nums">{{ $ad['ctr'] === null ? '—' : number_format($ad['ctr'], 2).'%' }}</td>
                        <td class="text-end tabular-nums">{{ $ad['cpc'] === null ? '—' : number_format($ad['cpc'], 2) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($ad['leads']) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($ad['qualified']) }}</td>
                        <td class="text-end tabular-nums font-medium">{{ $ad['cpl'] === null ? '—' : number_format($ad['cpl'], 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
