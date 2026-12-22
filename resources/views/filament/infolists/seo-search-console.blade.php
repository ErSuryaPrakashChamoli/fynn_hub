@php
    $report = $this->searchConsole();
    $percent = fn (?float $value): string => $value === null ? '—' : number_format($value, 2).'%';
    $position = fn (?float $value): string => $value === null ? '—' : number_format($value, 1);
@endphp
<div class="space-y-4">
    <p class="text-sm text-gray-500 dark:text-gray-400">
        @if ($report['connected'])
            Property {{ $report['site'] }} · {{ $report['imported_at'] === null ? 'not imported yet' : 'last import '.$report['imported_at']->format('d M Y, H:i') }}
        @elseif ($report['totals'] !== null)
            No longer imported; the figures below are those imported before.
        @else
            Not connected. Use Search Console → Connect Search Console to import the property's figures every night.
        @endif
    </p>

    @if ($report['last_error'])
        <p class="text-sm text-danger-600 dark:text-danger-400">The last import failed: {{ $report['last_error'] }}</p>
    @endif

    @if ($report['totals'] !== null)
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            @foreach (['clicks' => 'Clicks', 'impressions' => 'Impressions', 'ctr' => 'Click-through rate', 'position' => 'Average position'] as $key => $label)
                <x-figure :label="$label">
                    <x-slot:value>
                        @if ($key === 'ctr')
                            {{ $percent($report['totals'][$key]) }}
                        @elseif ($key === 'position')
                            {{ $position($report['totals'][$key]) }}
                        @else
                            {{ number_format($report['totals'][$key]) }}
                        @endif
                    </x-slot:value>
                </x-figure>
            @endforeach
        </div>
        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $report['period'] }}, Pacific days as Search Console counts them. Queries and pages add up each day's most clicked, so their totals can be lower than the property's.</p>

        <div class="grid gap-6 xl:grid-cols-2">
            @foreach (['Top queries' => $report['queries'], 'Top pages' => $report['pages']] as $heading => $rows)
                <div class="overflow-x-auto">
                    <div class="mb-2 text-sm font-medium">{{ $heading }}</div>
                    @if ($rows->isEmpty())
                        <p class="text-sm text-gray-500 dark:text-gray-400">None recorded.</p>
                    @else
                        <table class="fh-table">
                            <thead>
                                <tr>
                                    <th>{{ $heading === 'Top queries' ? 'Query' : 'Page' }}</th>
                                    <th class="text-end">Clicks</th>
                                    <th class="text-end">Impressions</th>
                                    <th class="text-end">CTR</th>
                                    <th class="text-end">Position</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <td class="break-all">{{ $row['value'] }}</td>
                                        <td class="text-end tabular-nums">{{ number_format($row['clicks']) }}</td>
                                        <td class="text-end tabular-nums">{{ number_format($row['impressions']) }}</td>
                                        <td class="text-end tabular-nums">{{ $percent($row['ctr']) }}</td>
                                        <td class="text-end tabular-nums">{{ $position($row['position']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            @endforeach
        </div>
    @elseif ($report['connected'])
        <p class="text-sm text-gray-500 dark:text-gray-400">No figures yet. Search Console has a day's figures after two to three days.</p>
    @endif
</div>
