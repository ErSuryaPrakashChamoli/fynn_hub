<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    @php
        $hours = fn (int $minutes): string => \App\Models\TimeEntry::duration($minutes);
        $cell = 'py-2 pe-3 text-end tabular-nums whitespace-nowrap';
    @endphp

    <x-filament::section :heading="$month" description="Capacity is each member's weekly hours over the month's weekdays, without taking off public holidays or leave; utilisation is billable client time as a share of it.">
        @if ($rows->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No members to show.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Member</th>
                            <th class="py-2 pe-3 text-end font-medium">Capacity</th>
                            <th class="py-2 pe-3 text-end font-medium">Logged</th>
                            <th class="py-2 pe-3 text-end font-medium">On clients</th>
                            <th class="py-2 pe-3 text-end font-medium">Billable</th>
                            <th class="py-2 pe-3 text-end font-medium">Utilisation</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap font-medium">{{ $row['member'] }}</td>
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
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Department</th>
                            <th class="py-2 pe-3 text-end font-medium">Members</th>
                            <th class="py-2 pe-3 text-end font-medium">Capacity</th>
                            <th class="py-2 pe-3 text-end font-medium">Logged</th>
                            <th class="py-2 pe-3 text-end font-medium">On clients</th>
                            <th class="py-2 pe-3 text-end font-medium">Billable</th>
                            <th class="py-2 pe-3 text-end font-medium">Utilisation</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($departments as $department)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap font-medium">{{ $department['department'] ?? 'No department' }}</td>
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
