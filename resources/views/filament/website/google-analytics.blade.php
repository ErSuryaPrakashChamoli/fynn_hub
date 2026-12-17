@php
    $totals = $figures['totals'];
    $description = collect([
        $figures['property'] === null ? 'No longer imported' : 'GA4 property '.$figures['property'],
        $figures['imported_at'] === null ? 'not imported yet' : 'last import '.$figures['imported_at']->format('d M Y, H:i'),
        $period.', by the property\'s days',
    ])->implode(' · ');
@endphp

<x-filament::section heading="Google Analytics" :description="$description">
    @if ($figures['last_error'])
        <p class="mb-4 text-sm text-danger-600 dark:text-danger-400">The last import failed: {{ $figures['last_error'] }}</p>
    @endif

    @if ($totals['days'] === 0)
        <p class="text-sm text-gray-500 dark:text-gray-400">No Google Analytics figures for {{ $period }}. Google Analytics needs a day or two to settle a day's figures; FLI reads the last days again every night.</p>
    @else
        <div class="grid gap-4 md:grid-cols-3 xl:grid-cols-6">
            @foreach (['sessions' => 'Sessions', 'new_users' => 'New users', 'page_views' => 'Page views', 'engaged_sessions' => 'Engaged sessions', 'engagement_rate' => 'Engagement rate', 'key_events' => 'Key events'] as $key => $label)
                <div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                    <div class="text-xl font-semibold tabular-nums">
                        @if ($key === 'engagement_rate')
                            {{ $totals[$key] === null ? '—' : number_format($totals[$key], 1).'%' }}
                        @elseif ($key === 'key_events')
                            {{ number_format($totals[$key], fmod($totals[$key], 1.0) === 0.0 ? 0 : 2) }}
                        @else
                            {{ number_format($totals[$key]) }}
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        <div class="mt-6 grid gap-6 xl:grid-cols-2">
            @foreach ([
                ['heading' => 'Channels', 'rows' => $figures['channels'], 'columns' => ['channel_group' => 'Channel', 'sessions' => 'Sessions', 'share' => 'Share', 'engaged_sessions' => 'Engaged', 'key_events' => 'Key events']],
                ['heading' => 'Sources', 'rows' => $figures['sources'], 'columns' => ['source' => 'Source', 'medium' => 'Medium', 'sessions' => 'Sessions', 'engaged_sessions' => 'Engaged', 'key_events' => 'Key events']],
            ] as $table)
                <div class="overflow-x-auto">
                    <div class="mb-2 text-sm font-medium">{{ $table['heading'] }}</div>
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                            <tr>
                                @foreach ($table['columns'] as $key => $label)
                                    <th @class(['py-2 pe-3 font-medium', 'text-end' => ! in_array($key, ['channel_group', 'source', 'medium'], true)])>{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($table['rows'] as $row)
                                <tr>
                                    @foreach ($table['columns'] as $key => $label)
                                        @if (in_array($key, ['channel_group', 'source', 'medium'], true))
                                            <td class="py-2 pe-3 break-all">{{ $row[$key] }}</td>
                                        @elseif ($key === 'share')
                                            <td class="py-2 pe-3 text-end tabular-nums">{{ $row[$key] === null ? '—' : number_format($row[$key], 1).'%' }}</td>
                                        @elseif ($key === 'key_events')
                                            <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row[$key], fmod($row[$key], 1.0) === 0.0 ? 0 : 2) }}</td>
                                        @else
                                            <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row[$key]) }}</td>
                                        @endif
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        </div>
    @endif
</x-filament::section>
