@php
    $groups = $this->keywordGroups();
@endphp
@if ($groups->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No keywords tracked yet.</p>
@else
    <div class="overflow-x-auto">
        <table class="fh-table">
            <thead>
                <tr>
                    <th>Group</th>
                    <th class="text-end">Keywords</th>
                    <th class="text-end">Ranking</th>
                    <th class="text-end">Top 3</th>
                    <th class="text-end">Top 10</th>
                    <th class="text-end">Average position</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($groups as $group)
                    <tr>
                        <td @class(['text-gray-500 dark:text-gray-400' => $group['group'] === null])>{{ $group['group'] ?? 'No group' }}</td>
                        <td class="text-end tabular-nums">{{ number_format($group['keywords']) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($group['ranking']) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($group['top_3']) }}</td>
                        <td class="text-end tabular-nums">{{ number_format($group['top_10']) }}</td>
                        <td class="text-end tabular-nums font-medium">{{ $group['average'] === null ? '—' : number_format($group['average'], 1) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
