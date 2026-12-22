@props(['report', 'result', 'display'])
@php
    $metrics = $report->metricList();
    $dimensionCount = count($report->dimensionList());
    $maxRows = \App\Services\Reports\CustomReportBuilder::MaxRows;
@endphp
@if ($result['rows'] === [])
    <p class="text-sm text-gray-500 dark:text-gray-400">No leads in these dates.</p>
@else
    @if (count($result['rows']) > $maxRows)
        <p class="mb-3 text-sm text-warning-600 dark:text-warning-400">Only the first {{ number_format($maxRows) }} of {{ number_format(count($result['rows'])) }} rows are shown. The totals and the export cover them all.</p>
    @endif
    <div class="overflow-x-auto">
        <table class="fh-table">
            <thead>
                <tr>
                    @foreach ($result['columns'] as $index => $column)
                        <th @class(['text-end' => $index >= $dimensionCount])>{{ $column }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach (array_slice($result['rows'], 0, $maxRows) as $row)
                    <tr>
                        @foreach (array_slice($row, 0, $dimensionCount) as $label)
                            <td>{{ $label }}</td>
                        @endforeach
                        @foreach ($metrics as $index => $metric)
                            <td class="text-end tabular-nums">{{ $display($metric, $row[$dimensionCount + $index]) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    @foreach (array_slice($result['totals'], 0, $dimensionCount) as $label)
                        <td>{{ $label }}</td>
                    @endforeach
                    @foreach ($metrics as $index => $metric)
                        <td class="text-end tabular-nums">{{ $display($metric, $result['totals'][$dimensionCount + $index]) }}</td>
                    @endforeach
                </tr>
            </tfoot>
        </table>
    </div>
@endif
