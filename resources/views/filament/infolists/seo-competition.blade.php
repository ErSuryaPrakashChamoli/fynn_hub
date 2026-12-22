@php
    $rows = $this->competition();
@endphp
@if (count($rows) < 2)
    <p class="text-sm text-gray-500 dark:text-gray-400">No competitors yet. Add a competitor's domain, then import its positions from a rank tracker export.</p>
@else
    <div class="overflow-x-auto">
        <table class="fh-table">
            <thead>
                <tr>
                    <th>Site</th>
                    <th class="text-end">Ranking</th>
                    <th class="text-end">Top 3</th>
                    <th class="text-end">Top 10</th>
                    <th class="text-end">Average position</th>
                    <th class="text-end">Ahead of this site</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td @class(['font-medium' => $row['competitor_id'] === null])>{{ $row['label'] }}</td>
                        <td class="text-end tabular-nums">{{ number_format($row['ranking']) }} of {{ number_format($row['keywords']) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($row['top_3']) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($row['top_10']) }}</td>
                        <td class="text-end tabular-nums">{{ $row['average'] === null ? '—' : number_format($row['average'], 1) }}</td>
                        <td class="text-end tabular-nums">{{ $row['ahead'] === null ? '' : number_format($row['ahead']).' keywords' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
