<x-filament-panels::page>
    {{ $this->form }}

    <x-filament::section heading="By client" :description="$month.' · what the active agreements promise against what was delivered (approved or published)'">
        @if ($rows->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No agreements or deliverables in this month.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Client</th>
                            <th class="py-2 pe-3 text-end font-medium">Committed</th>
                            <th class="py-2 pe-3 text-end font-medium">Planned</th>
                            <th class="py-2 pe-3 text-end font-medium">In progress</th>
                            <th class="py-2 pe-3 text-end font-medium">Awaiting approval</th>
                            <th class="py-2 pe-3 text-end font-medium">Delivered</th>
                            <th class="py-2 pe-3 text-end font-medium">Overdue</th>
                            <th class="py-2 pe-3 text-end font-medium">Remaining</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">
                                    <a href="{{ $deliverablesUrl }}?{{ http_build_query(['filters' => ['period' => ['value' => $monthKey], 'workspace_id' => ['value' => $row['workspace_id']]]]) }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $row['workspace'] }}</a>
                                </td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['committed']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums {{ $row['planned'] < $row['committed'] ? 'text-warning-600' : '' }}">{{ number_format($row['planned']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['in_progress']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['awaiting_approval']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['delivered']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums {{ $row['overdue'] > 0 ? 'text-danger-600 font-medium' : '' }}">{{ number_format($row['overdue']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['remaining']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="border-t border-gray-300 font-medium dark:border-white/20">
                        <tr>
                            <td class="py-2 pe-3">Total</td>
                            @foreach ($totals as $total)
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($total) }}</td>
                            @endforeach
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Team workload" description="Outstanding deliverables of every month, by the person they are assigned to">
        @if ($workload->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">Nobody has outstanding work assigned.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Team member</th>
                            <th class="py-2 pe-3 text-end font-medium">Outstanding</th>
                            <th class="py-2 pe-3 text-end font-medium">Overdue</th>
                            <th class="py-2 pe-3 text-end font-medium">Due in 7 days</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($workload as $member)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $member['name'] }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($member['open']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums {{ $member['overdue'] > 0 ? 'text-danger-600 font-medium' : '' }}">{{ number_format($member['overdue']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($member['due_soon']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
    <x-filament::section heading="Workload against capacity" description="Planned hours of open deliverables, project tasks and content tasks in the week they are due (overdue work counts this week), against each member's weekly capacity. Work without an estimate takes the standard hours of its kind.">
        @if ($capacity['rows']->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No team members work on delivery or content.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Team member</th>
                            <th class="py-2 pe-3 text-end font-medium">Capacity a week</th>
                            @foreach ($capacity['weeks'] as $index => $week)
                                <th class="py-2 pe-3 text-end font-medium">{{ $index === 0 ? 'This week' : 'Week of '.$week->format('d M') }}</th>
                            @endforeach
                            <th class="py-2 pe-3 text-end font-medium">No due date</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($capacity['rows'] as $member)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">
                                    {{ $member['name'] }}
                                    @if ($member['over_allocated'])
                                        <x-filament::badge color="danger" class="ms-1 inline-flex">Over capacity</x-filament::badge>
                                    @endif
                                    @if ($member['not_estimated'] > 0)
                                        <span class="ms-1 text-xs text-gray-500 dark:text-gray-400">({{ $member['not_estimated'] }} task(s) not estimated)</span>
                                    @endif
                                </td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($member['capacity'], 1) }} h</td>
                                @foreach ($member['weeks'] as $hours)
                                    <td class="py-2 pe-3 text-end tabular-nums {{ $hours > $member['capacity'] ? 'text-danger-600 font-medium' : '' }}">{{ number_format($hours, 1) }} h</td>
                                @endforeach
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($member['unscheduled'], 1) }} h</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
    @if ($capacity['departments']->contains(fn (array $department): bool => $department['department'] !== null))
        <x-filament::section heading="Workload by department" description="Each department's capacity and planned hours are the sum of its members' above. A department is over capacity when a week holds more than its members can give together.">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Department</th>
                            <th class="py-2 pe-3 text-end font-medium">Capacity a week</th>
                            @foreach ($capacity['weeks'] as $index => $week)
                                <th class="py-2 pe-3 text-end font-medium">{{ $index === 0 ? 'This week' : 'Week of '.$week->format('d M') }}</th>
                            @endforeach
                            <th class="py-2 pe-3 text-end font-medium">No due date</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($capacity['departments'] as $department)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">
                                    {{ $department['department'] ?? 'No department' }}
                                    <span class="ms-1 text-xs text-gray-500 dark:text-gray-400">({{ $department['members'] }} {{ \Illuminate\Support\Str::plural('member', $department['members']) }})</span>
                                    @if ($department['over_allocated'])
                                        <x-filament::badge color="danger" class="ms-1 inline-flex">Over capacity</x-filament::badge>
                                    @endif
                                </td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($department['capacity'], 1) }} h</td>
                                @foreach ($department['weeks'] as $hours)
                                    <td class="py-2 pe-3 text-end tabular-nums {{ $hours > $department['capacity'] ? 'text-danger-600 font-medium' : '' }}">{{ number_format($hours, 1) }} h</td>
                                @endforeach
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($department['unscheduled'], 1) }} h</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
