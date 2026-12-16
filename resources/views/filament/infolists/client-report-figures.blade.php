@php
    $report = $getRecord();
    $lines = \App\Services\Clients\ClientReports::lines($report->figures);
@endphp
<div class="overflow-x-auto">
    <table class="w-full text-left text-sm">
        <thead class="text-xs text-gray-500 dark:text-gray-400">
            <tr>
                <th class="py-2 pe-3 font-medium">Figure</th>
                <th class="py-2 pe-3 text-end font-medium">{{ $report->month->format('F Y') }}</th>
                <th class="py-2 pe-3 text-end font-medium">{{ $report->month->subMonthNoOverflow()->format('F Y') }}</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
            @foreach ($lines as $line)
                <tr>
                    <td class="py-2 pe-3">{{ $line['label'] }}</td>
                    <td class="py-2 pe-3 text-end font-medium tabular-nums">{{ $line['current'] }}</td>
                    <td class="py-2 pe-3 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $line['previous'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
