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
                <table class="fh-table">
                    <thead>
                        <tr>
                            @foreach ($table['columns'] as $column)
                                <th>{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($table['rows'] as $row)
                            <tr>
                                @foreach ($row as $value)
                                    <td class="max-w-sm tabular-nums break-words">{{ $cell($value) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endforeach
</div>
