<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    @php
        $hours = fn (int $minutes): string => \App\Models\TimeEntry::duration($minutes);
        $cell = 'text-end tabular-nums whitespace-nowrap';
    @endphp

    <x-filament::section :heading="$month" description="Capacity is each member's weekly hours over the month's weekdays, without taking off public holidays or leave; utilisation is billable client time as a share of it.">
        @if ($rows->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No members to show.</p>
        @else
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th class="text-end">Capacity</th>
                            <th class="text-end">Logged</th>
                            <th class="text-end">On clients</th>
                            <th class="text-end">Billable</th>
                            <th class="text-end">Utilisation</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td class="whitespace-nowrap font-medium">{{ $row['member'] }}</td>
                                <td class="{{ $cell }}">{{ $hours($row['capacity_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($row['logged_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($row['client_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($row['billable_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $row['utilisation'] === null ? '—' : number_format($row['utilisation'], 1).'%' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @if ($departments->contains(fn (array $department): bool => $department['department'] !== null))
        <x-filament::section heading="By department" description="Each department's figures are the sum of its members' above.">
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Department</th>
                            <th class="text-end">Members</th>
                            <th class="text-end">Capacity</th>
                            <th class="text-end">Logged</th>
                            <th class="text-end">On clients</th>
                            <th class="text-end">Billable</th>
                            <th class="text-end">Utilisation</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($departments as $department)
                            <tr>
                                <td class="whitespace-nowrap font-medium">{{ $department['department'] ?? 'No department' }}</td>
                                <td class="{{ $cell }}">{{ $department['members'] }}</td>
                                <td class="{{ $cell }}">{{ $hours($department['capacity_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($department['logged_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($department['client_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $hours($department['billable_minutes']) }}</td>
                                <td class="{{ $cell }}">{{ $department['utilisation'] === null ? '—' : number_format($department['utilisation'], 1).'%' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
