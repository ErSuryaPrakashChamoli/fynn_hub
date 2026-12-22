<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    <p class="hidden text-sm print:block">{{ $range }}</p>

    <x-filament::section heading="Messages" :description="$range.' · messages prepared in this period, by where they stand now'">
        <div class="grid grid-cols-2 gap-4 md:grid-cols-4 xl:grid-cols-7">
            @foreach ([['Prepared', $totals['prepared']], ['Sent', $totals['sent']], ['Waiting', $totals['waiting']], ['Not sent', $totals['skipped']], ['Failed', $totals['failed']], ['Clicked', $totals['clicked']], ['Unsubscribes', $totals['unsubscribes']]] as [$label, $value])
                <x-figure :label="$label" :value="number_format($value)">
                    @if ($label === 'Clicked')
                        {{ $totals['click_rate'] === null ? 'No marketing messages sent' : number_format($totals['click_rate'], 2).' per 100 marketing messages sent' }}
                    @elseif ($label === 'Unsubscribes')
                        {{ $totals['unsubscribe_rate'] === null ? 'No marketing messages sent' : number_format($totals['unsubscribe_rate'], 2).' per 100 marketing messages sent' }}
                    @endif
                </x-figure>
            @endforeach
        </div>

        @if ($skipReasons !== [])
            <div class="mt-4 text-sm">
                <div class="mb-1 text-xs font-medium text-gray-500 dark:text-gray-400">Why messages were not sent</div>
                <ul class="grid gap-1 md:grid-cols-2">
                    @foreach ($skipReasons as $reason => $count)
                        <li class="flex justify-between gap-4 border-b border-gray-100 py-1 dark:border-white/5"><span>{{ $reason }}</span><span class="tabular-nums">{{ number_format($count) }}</span></li>
                    @endforeach
                </ul>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Campaigns" description="Campaigns with messages prepared, clicks or unsubscribes in this period">
        @if ($campaigns->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No campaign messages in this period.</p>
        @else
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Campaign</th>
                            <th>Channel</th>
                            @foreach (['Prepared', 'Sent', 'Waiting', 'Not sent', 'Failed', 'Clicked', 'Unsubscribes'] as $heading)
                                <th class="text-end">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($campaigns as $row)
                            <tr>
                                <td>{{ $row['name'] }}</td>
                                <td>{{ $row['channel'] }}</td>
                                @foreach (['prepared', 'sent', 'waiting', 'skipped', 'failed', 'clicked', 'unsubscribes'] as $column)
                                    <td class="text-end tabular-nums">{{ number_format($row[$column]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Workflows" description="Leads that started a workflow in this period, by where they stand now, and the workflow's messages">
        @if ($workflows->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No workflow activity in this period.</p>
        @else
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Workflow</th>
                            @foreach (['Started', 'In progress', 'Completed', 'Reached the goal', 'Stopped', 'Sent', 'Not sent', 'Clicked', 'Unsubscribes'] as $heading)
                                <th class="text-end">{{ $heading }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($workflows as $row)
                            <tr>
                                <td>{{ $row['name'] }}</td>
                                @foreach (['started', 'active', 'completed', 'exited', 'stopped', 'sent', 'skipped', 'clicked', 'unsubscribes'] as $column)
                                    <td class="text-end tabular-nums">{{ number_format($row[$column]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
