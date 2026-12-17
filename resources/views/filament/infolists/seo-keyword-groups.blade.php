@php
    $groups = $this->keywordGroups();
@endphp
@if ($groups->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No keywords tracked yet.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="text-xs text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="py-2 pe-3 font-medium">Group</th>
                    <th class="py-2 pe-3 text-end font-medium">Keywords</th>
                    <th class="py-2 pe-3 text-end font-medium">Ranking</th>
                    <th class="py-2 pe-3 text-end font-medium">Top 3</th>
                    <th class="py-2 pe-3 text-end font-medium">Top 10</th>
                    <th class="py-2 pe-3 text-end font-medium">Average position</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($groups as $group)
                    <tr>
                        <td @class(['py-2 pe-3', 'text-gray-500 dark:text-gray-400' => $group['group'] === null])>{{ $group['group'] ?? 'No group' }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($group['keywords']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($group['ranking']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($group['top_3']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($group['top_10']) }}</td>
                        <td class="py-2 pe-3 text-end tabular-nums font-medium">{{ $group['average'] === null ? '—' : number_format($group['average'], 1) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
