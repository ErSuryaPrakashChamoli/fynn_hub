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
                    <table class="fh-table">
                        <thead>
                            <tr>
                                <th>Routed then by</th>
                                <th class="text-end">Leads</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($result['taken_from'] as $row)
                                <tr>
                                    <td>{{ $row['label'] }}</td>
                                    <td class="text-end tabular-nums">{{ number_format($row['leads']) }}</td>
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
                    <table class="mt-4 fh-table">
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th class="text-end">Got them</th>
                                <th class="text-end">In the replay</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($result['employees'] as $row)
                                <tr>
                                    <td>{{ $row['name'] }} <span class="text-xs text-gray-500">{{ $row['lms_employee_id'] }}</span></td>
                                    <td class="text-end tabular-nums">{{ number_format($row['actual']) }}</td>
                                    <td class="text-end tabular-nums">{{ number_format($row['replay']) }}</td>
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
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Lead</th>
                            <th>Received</th>
                            <th>What happened</th>
                            <th>In the replay</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($result['changes'] as $row)
                            <tr>
                                <td class="whitespace-nowrap">{{ $row['reference'] }}</td>
                                <td class="whitespace-nowrap">{{ $row['received_at'] }}</td>
                                <td>{{ $row['actual'] }}</td>
                                <td>{{ $row['replay'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
