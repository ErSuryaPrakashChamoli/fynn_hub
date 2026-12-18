<x-filament-panels::page>
    {{ $this->form }}

    @if ($result === null)
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Choose the days and press Replay. Nothing is saved and the LMS is not asked.
        </p>
    @else
        <x-filament::section heading="Leads it would take" :description="$result['from'].' to '.$result['until'].' · '.$result['strategy'].' · seed '.$result['seed']">
            <div class="space-y-3 text-sm">
                <p>
                    {{ number_format($result['taken']) }} of {{ number_format($result['leads']) }} routed {{ $result['leads'] === 1 ? 'lead' : 'leads' }}.
                    @if ($result['released'] > 0)
                        {{ $result['released'] === 1 ? '1 lead this policy routed would' : number_format($result['released']).' leads this policy routed would' }} now go elsewhere.
                    @endif
                </p>

                @if ($result['capped'])
                    <p class="text-warning-600 dark:text-warning-400">Only the first {{ number_format(\App\Services\Distribution\DistributionReplay::MaxLeads) }} leads of these days were replayed. Choose fewer days to see the rest.</p>
                @endif

                @if ($result['taken_from'] !== [])
                    <table class="w-full text-left">
                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pe-3 font-medium">Routed then by</th>
                                <th class="py-2 text-end font-medium">Leads</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($result['taken_from'] as $row)
                                <tr>
                                    <td class="py-2 pe-3">{{ $row['label'] }}</td>
                                    <td class="py-2 text-end tabular-nums">{{ number_format($row['leads']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </x-filament::section>

        @if ($result['taken'] > 0)
            <x-filament::section heading="Compared with what happened">
                <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                    @foreach ([
                        'same' => 'Same employee',
                        'different' => 'Another employee',
                        'nobody_free' => 'Nobody free, so: '.$result['fallback'],
                        'pool' => 'Published to the pool',
                        'lms' => 'Left to the LMS',
                        'no_list' => 'No employee list kept',
                    ] as $key => $label)
                        @if ($result['results'][$key] > 0)
                            <div>
                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                                <dd class="tabular-nums">{{ number_format($result['results'][$key]) }}</dd>
                            </div>
                        @endif
                    @endforeach
                </dl>

                @if ($result['employees'] !== [])
                    <table class="mt-4 w-full text-left text-sm">
                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pe-3 font-medium">Employee</th>
                                <th class="py-2 pe-3 text-end font-medium">Got them</th>
                                <th class="py-2 text-end font-medium">In the replay</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($result['employees'] as $row)
                                <tr>
                                    <td class="py-2 pe-3">{{ $row['name'] }} <span class="text-xs text-gray-500">{{ $row['lms_employee_id'] }}</span></td>
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['actual']) }}</td>
                                    <td class="py-2 text-end tabular-nums">{{ number_format($row['replay']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">
                    Employees are chosen from the list the LMS gave at each lead's first routing, with the capacity it reported then, not as the replay's own choices would have changed it.
                    The weighted draw uses performance up to the start of the lead's day; a single draw can land on someone else, so compare the totals per employee.
                    Leads first routed by a pool or by the LMS's own rules have no list, nor does a list without team names when the policy names teams.
                </p>
            </x-filament::section>
        @endif

        @if ($result['changes'] !== [])
            <x-filament::section heading="Leads that would go differently" :description="count($result['changes']) === \App\Services\Distribution\DistributionReplay::MaxChanges ? 'The first '.\App\Services\Distribution\DistributionReplay::MaxChanges.' only.' : null">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Lead</th>
                            <th class="py-2 pe-3 font-medium">Received</th>
                            <th class="py-2 pe-3 font-medium">What happened</th>
                            <th class="py-2 font-medium">In the replay</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($result['changes'] as $row)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $row['reference'] }}</td>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $row['received_at'] }}</td>
                                <td class="py-2 pe-3">{{ $row['actual'] }}</td>
                                <td class="py-2">{{ $row['replay'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
