@php
    $rows = $this->competition();
@endphp
@if (count($rows) < 2)
    <p class="text-sm text-gray-500 dark:text-gray-400">No competitors yet. Add a competitor's domain, then import its positions from a rank tracker export.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="text-xs text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="py-2 pe-3 font-medium">Site</th>
                    <th class="py-2 pe-3 text-end font-medium">Ranking</th>
                    <th class="py-2 pe-3 text-end font-medium">Top 3</th>
                    <th class="py-2 pe-3 text-end font-medium">Top 10</th>
                    <th class="py-2 pe-3 text-end font-medium">Average position</th>
                    <th class="py-2 pe-3 text-end font-medium">Ahead of this site</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($rows as $row)
                    <tr>
                        <td @class(['py-2 pe-3', 'font-medium' => $row['competitor_id'] === null])>{{ $row['label'] }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['ranking']) }} of {{ number_format($row['keywords']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['top_3']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['top_10']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ $row['average'] === null ? '—' : number_format($row['average'], 1) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ $row['ahead'] === null ? '' : number_format($row['ahead']).' keywords' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
