<x-filament::section :heading="$heading" :description="$description">
    @if ($rows->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">Nothing recorded in this period.</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                        @foreach ($columns as $key => $label)
                            <th @class(['py-2 pe-3 font-medium', 'text-end' => is_int($rows->first()[$key] ?? null) || str_ends_with($key, '_rate')])>{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($rows as $row)
                        <tr>
                            @foreach ($columns as $key => $label)
                                @if (str_ends_with($key, '_rate'))
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ $row[$key] === null ? '—' : number_format($row[$key], 1).'%' }}</td>
                                @elseif (is_int($row[$key]))
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row[$key]) }}</td>
                                @else
                                    <td class="py-2 pe-3 break-all">{{ $row[$key] ?? '—' }}</td>
                                @endif
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament::section>
