@php
    /** @var \App\Models\WebsiteExperiment $experiment */
@endphp
<div class="space-y-3 text-sm">
    <p class="text-gray-600 dark:text-gray-300">
        Conversion: {{ (new \App\Services\Website\WebsiteGoal($experiment->goal_event, $experiment->goal_value))->describe() }}, after first seeing the experiment.
        @if ($experiment->started_at)
            Running since {{ $experiment->started_at->format('d M Y') }}@if ($experiment->stopped_at), stopped {{ $experiment->stopped_at->format('d M Y') }}@endif.
        @endif
    </p>
    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead class="text-xs text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="py-2 pe-3 font-medium">Variant</th>
                    <th class="py-2 pe-3 text-end font-medium">Visitors</th>
                    <th class="py-2 pe-3 text-end font-medium">Conversions</th>
                    <th class="py-2 pe-3 text-end font-medium">Rate</th>
                    <th class="py-2 pe-3 text-end font-medium">vs control</th>
                    <th class="py-2 pe-3 font-medium">Verdict</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($results as $index => $row)
                    <tr>
                        <td class="py-2 pe-3">{{ $row['label'] }} <span class="text-xs text-gray-500 dark:text-gray-400">({{ $row['key'] }}{{ $index === 0 ? ', control' : '' }})</span></td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['visitors']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['conversions']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ $row['rate'] === null ? '—' : number_format($row['rate'], 2).'%' }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ $row['uplift'] === null ? '—' : ($row['uplift'] > 0 ? '+' : '').number_format($row['uplift'], 1).'%' }}</td>
                        <td class="py-2 pe-3">
                            @if ($index === 0)
                                —
                            @elseif ($row['significant'])
                                <span class="font-medium {{ $row['uplift'] > 0 ? 'text-success-600' : 'text-danger-600' }}">{{ $row['uplift'] > 0 ? 'Better' : 'Worse' }} (p = {{ number_format($row['p_value'], 3) }})</span>
                            @elseif (! $row['enough_visitors'] || ! $results[0]['enough_visitors'])
                                Needs at least {{ $minimum }} visitors per variant
                            @else
                                No clear difference yet{{ $row['p_value'] === null ? '' : ' (p = '.number_format($row['p_value'], 3).')' }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="text-xs text-gray-500 dark:text-gray-400">
        A difference is called only when the two-sided two-proportion test gives p below {{ $significance }} and each variant has at least {{ $minimum }} visitors. Decide the run length in advance: checking often and stopping at the first good result overstates the effect.
    </p>
</div>
