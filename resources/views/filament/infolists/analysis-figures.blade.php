@php
    $cell = fn (mixed $value): string => match (true) {
        $value === null || $value === '' => '—',
        is_int($value) => number_format($value),
        is_float($value) => rtrim(rtrim(number_format($value, 2), '0'), '.'),
        default => (string) $value,
    };
@endphp
<div class="space-y-6">
    @foreach ($this->record->figures as $table)
        <div>
            <h3 class="mb-2 text-sm font-medium">{{ $table['heading'] }}</h3>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            @foreach ($table['columns'] as $column)
                                <th class="py-2 pe-3 font-medium">{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($table['rows'] as $row)
                            <tr>
                                @foreach ($row as $value)
                                    <td class="max-w-sm py-2 pe-3 align-top tabular-nums break-words">{{ $cell($value) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endforeach
</div>
