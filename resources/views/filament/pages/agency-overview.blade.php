<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    @php
        $cell = 'text-end tabular-nums whitespace-nowrap';
        $money = fn (float $amount, string $currency): string => \Illuminate\Support\Number::currency($amount, $currency, 'en_IN');
        $hours = fn (int $minutes): string => \App\Models\TimeEntry::duration($minutes);
        $muted = 'text-sm text-gray-500 dark:text-gray-400';
    @endphp

    @if ($retention !== null)
        <x-filament::section
            heading="Clients kept"
            :description="'Clients with an agreement in force on '.$retention['from']->format('d M Y').' and on '.$retention['until']->format('d M Y').'. A paused agreement keeps the client; a draft does not count.'"
        >
            @if ($retention['at_start'] === 0 && $retention['at_end'] === 0)
                <p class="{{ $muted }}">No agreements in force over these twelve months.</p>
            @else
                <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                    <x-figure label="Retention" :value="$retention['rate'] === null ? '—' : number_format($retention['rate'], 1).'%'" />
                    <x-figure label="Kept" :value="$retention['retained'].' of '.$retention['at_start']" />
                    <x-figure label="Won" :value="count($retention['won'])" />
                    <x-figure label="Lost" :value="count($retention['lost'])" />
                </div>
                @if ($retention['won'] !== [])
                    <p class="mt-4 text-sm"><span class="font-medium">Won:</span> {{ implode(', ', $retention['won']) }}</p>
                @endif
                @if ($retention['lost'] !== [])
                    <p class="mt-2 text-sm"><span class="font-medium">Lost:</span> {{ implode(', ', $retention['lost']) }}</p>
                @endif
            @endif
        </x-filament::section>
    @endif

    @if ($receivables !== null)
        <x-filament::section heading="What clients owe today" description="Aged by days past the due date, exactly as on each client's statement; open a statement for the invoices behind the figures.">
            @if ($receivables['rows']->isEmpty())
                <p class="{{ $muted }}">No client owes anything.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="fh-table">
                        <thead>
                            <tr>
                                <th>{{ $label }}</th>
                                @foreach ($buckets as $title)
                                    <th class="text-end">{{ $title }}</th>
                                @endforeach
                                <th class="text-end">Balance</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($receivables['rows'] as $row)
                                <tr>
                                    <td class="whitespace-nowrap font-medium">
                                        <a href="{{ $statementUrl($row['workspace_id'], $row['currency']) }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $row['workspace'] }}</a>
                                    </td>
                                    @foreach ($buckets as $bucket => $title)
                                        <td class="{{ $cell }}">{{ $row['ageing'][$bucket] != 0 ? $money($row['ageing'][$bucket], $row['currency']) : '' }}</td>
                                    @endforeach
                                    <td class="{{ $cell }} font-medium">{{ $money($row['balance'], $row['currency']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            @foreach ($receivables['totals'] as $currency => $total)
                                <tr>
                                    <td class="whitespace-nowrap">Total, {{ $currency }}</td>
                                    @foreach ($buckets as $bucket => $title)
                                        <td class="{{ $cell }}">{{ $money($total['ageing'][$bucket], $currency) }}</td>
                                    @endforeach
                                    <td class="{{ $cell }}">{{ $money($total['balance'], $currency) }}</td>
                                </tr>
                            @endforeach
                        </tfoot>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif

    <x-filament::section heading="Leads waiting for an outcome" description="Leads not yet disbursed, closed by the LMS, rejected in review or found not distributable, by days since they were received. Carry forward and on hold count as waiting.">
        @if ($leads->isEmpty())
            <p class="{{ $muted }}">No leads are waiting.</p>
        @else
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>{{ $label }}</th>
                            @foreach ($leadAges as $title)
                                <th class="text-end">{{ $title }}</th>
                            @endforeach
                            <th class="text-end">Waiting</th>
                            <th class="text-end">Not yet with the LMS</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($leads as $row)
                            <tr>
                                <td class="whitespace-nowrap font-medium">{{ $row['workspace'] ?? 'Not tied to a '.strtolower($label) }}</td>
                                @foreach ($leadAges as $age => $title)
                                    <td class="{{ $cell }} {{ $age === 'over_90' && $row['ages'][$age] > 0 ? 'text-danger-600 font-medium' : '' }}">{{ $row['ages'][$age] }}</td>
                                @endforeach
                                <td class="{{ $cell }} font-medium">{{ $row['waiting'] }}</td>
                                <td class="{{ $cell }}">{{ $row['not_with_lms'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @if ($health !== null)
        <x-filament::section heading="Delivery health" :description="'Work committed and delivered in '.$month.', and what is late today.'">
            @if ($health->isEmpty())
                <p class="{{ $muted }}">No active clients.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="fh-table">
                        <thead>
                            <tr>
                                <th>{{ $label }}</th>
                                <th class="text-end">Committed</th>
                                <th class="text-end">Delivered</th>
                                <th class="text-end">Deliverables late</th>
                                <th class="text-end">Requests late</th>
                                <th class="text-end">Requests unanswered</th>
                                <th class="text-end">Projects late</th>
                                <th>Health</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($health as $row)
                                <tr>
                                    <td class="whitespace-nowrap font-medium">{{ $row['workspace'] }}</td>
                                    <td class="{{ $cell }}">{{ $row['committed'] }}</td>
                                    <td class="{{ $cell }}">{{ $row['delivered'] }}</td>
                                    <td class="{{ $cell }}">{{ $row['overdue_deliverables'] }}</td>
                                    <td class="{{ $cell }}">{{ $row['overdue_requests'] }}</td>
                                    <td class="{{ $cell }}">{{ $row['unanswered_requests'] }}</td>
                                    <td class="{{ $cell }}">{{ $row['overdue_projects'] }}</td>
                                    <td>
                                        <x-filament::badge :color="$row['on_track'] ? 'success' : 'danger'" class="inline-flex">{{ $row['on_track'] ? 'On track' : 'Needs attention' }}</x-filament::badge>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif

    @if ($allocation !== null)
        <x-filament::section heading="Time agreed against time logged" :description="'Hours a month each active agreement allots to its team, against the time logged on the '.strtolower($label).' in '.$month.'.'">
            @if ($allocation->isEmpty())
                <p class="{{ $muted }}">No time agreed or logged on clients this month.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="fh-table">
                        <thead>
                            <tr>
                                <th>{{ $label }} and member</th>
                                <th class="text-end">Agreed</th>
                                <th class="text-end">Logged</th>
                                <th class="text-end">Logged of agreed</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($allocation as $client)
                                @php($over = $client['allocated_minutes'] > 0 && $client['logged_minutes'] > $client['allocated_minutes'])
                                <tr>
                                    <td class="whitespace-nowrap font-medium">
                                        {{ $client['workspace'] }}
                                        @if ($over)
                                            <x-filament::badge color="warning" class="ms-1 inline-flex">Over the agreed time</x-filament::badge>
                                        @endif
                                    </td>
                                    <td class="{{ $cell }} font-medium">{{ $hours($client['allocated_minutes']) }}</td>
                                    <td class="{{ $cell }} font-medium">{{ $hours($client['logged_minutes']) }}</td>
                                    <td class="{{ $cell }} font-medium">{{ $client['allocated_minutes'] > 0 ? number_format($client['logged_minutes'] / $client['allocated_minutes'] * 100, 1).'%' : '—' }}</td>
                                </tr>
                                @foreach ($client['members'] as $member)
                                    <tr>
                                        <td class="ps-6 whitespace-nowrap {{ $muted }}">{{ $member['name'] }}</td>
                                        <td class="{{ $cell }}">{{ $hours($member['allocated_minutes']) }}</td>
                                        <td class="{{ $cell }}">{{ $hours($member['logged_minutes']) }}</td>
                                        <td class="{{ $cell }}">{{ $member['allocated_minutes'] > 0 ? number_format($member['logged_minutes'] / $member['allocated_minutes'] * 100, 1).'%' : '—' }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif

    @if ($departments !== null)
        <x-filament::section heading="Departments" :description="'Time logged in '.$month.' against capacity, each department the sum of its members; this week\'s planned hours from open work, where delivery is in the plan.'">
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Department</th>
                            <th class="text-end">Members</th>
                            <th class="text-end">Capacity</th>
                            <th class="text-end">Logged</th>
                            <th class="text-end">Billable</th>
                            <th class="text-end">Utilisation</th>
                            @if ($workload->isNotEmpty())
                                <th class="text-end">Planned this week</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($departments as $department)
                            @php($planned = $workload->get((string) $department['department']))
                            <tr>
                                <td class="whitespace-nowrap font-medium">{{ $department['department'] ?? 'No department' }}</td>
                                <td class="{{ $cell }}">{{ $department['members'] }}</td>
                                <td class="{{ $cell }}">{{ $hours($department['capacity_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($department['logged_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($department['billable_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $department['utilisation'] === null ? '—' : number_format($department['utilisation'], 1).'%' }}</td>
                                @if ($workload->isNotEmpty())
                                    <td class="{{ $cell }} {{ $planned !== null && $planned['over_allocated'] ? 'text-danger-600 font-medium' : '' }}">{{ $planned === null ? '—' : number_format($planned['weeks'][0], 1).' of '.number_format($planned['capacity'], 1).' h' }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
