@php
    $report = $getRecord();
    $lines = \App\Services\Clients\ClientReports::lines($report->figures);
@endphp
<div class="overflow-x-auto">
    <table class="fh-table">
        <thead>
            <tr>
                <th>Figure</th>
                <th class="text-end">{{ $report->month->format('F Y') }}</th>
                <th class="text-end">{{ $report->month->subMonthNoOverflow()->format('F Y') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ $line['label'] }}</td>
                    <td class="text-end font-medium tabular-nums">{{ $line['current'] }}</td>
                    <td class="text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $line['previous'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
