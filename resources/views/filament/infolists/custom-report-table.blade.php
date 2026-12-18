@php
    $result = $this->result();
    $metrics = $this->record->metricList();
    $dimensionCount = count($this->record->dimensionList());
    $maxRows = \App\Services\Reports\CustomReportBuilder::MaxRows;
@endphp
@if ($result['rows'] === [])
    <p class="text-sm text-gray-500 dark:text-gray-400">No leads in these dates.</p>
@else
    @if (count($result['rows']) > $maxRows)
        <p class="mb-3 text-sm text-warning-600 dark:text-warning-400">Only the first {{ number_format($maxRows) }} of {{ number_format(count($result['rows'])) }} rows are shown. The totals and the export cover them all.</p>
    @endif
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="text-xs text-gray-500 dark:text-gray-400">
                <tr>
                    @foreach ($result['columns'] as $index => $column)
                        <th @class(['py-2 pe-3 font-medium', 'text-end' => $index >= $dimensionCount])>{{ $column }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach (array_slice($result['rows'], 0, $maxRows) as $row)
                    <tr>
                        @foreach (array_slice($row, 0, $dimensionCount) as $label)
                            <td class="py-2 pe-3">{{ $label }}</td>
                        @endforeach
                        @foreach ($metrics as $index => $metric)
                            <td class="py-2 pe-3 text-end tabular-nums">{{ $this->display($metric, $row[$dimensionCount + $index]) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="border-t border-gray-300 font-medium dark:border-white/20">
                <tr>
                    @foreach (array_slice($result['totals'], 0, $dimensionCount) as $label)
                        <td class="py-2 pe-3">{{ $label }}</td>
                    @endforeach
                    @foreach ($metrics as $index => $metric)
                        <td class="py-2 pe-3 text-end tabular-nums">{{ $this->display($metric, $result['totals'][$dimensionCount + $index]) }}</td>
                    @endforeach
                </tr>
            </tfoot>
        </table>
    </div>
@endif
