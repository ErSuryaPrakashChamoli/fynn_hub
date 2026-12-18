<div class="space-y-4 text-sm">
    @if ($simulation === null)
        <p class="text-gray-500 dark:text-gray-400">
            {{ $lead === null ? 'There are no leads to simulate with yet.' : 'Save the policy first.' }}
        </p>
    @else
        <p class="text-gray-500 dark:text-gray-400">
            Sample lead {{ $lead->reference }}
            ({{ $lead->product?->name ?? 'no product' }}, {{ $lead->city ?? 'no city' }}).
            Nothing is assigned; the LMS is asked only for its eligible employees.
        </p>

        @if ($simulation['teams'] !== [])
            <p>
                Only employees of the teams {{ implode(', ', $simulation['teams']) }}.
                @if ($simulation['outside_teams'] > 0)
                    {{ $simulation['outside_teams'] === 1 ? '1 other eligible employee is' : $simulation['outside_teams'].' other eligible employees are' }} left out.
                @endif
            </p>
        @endif

        @if ($simulation['problem'])
            <p class="text-warning-600 dark:text-warning-400">{{ $simulation['problem'] }}</p>
        @elseif ($simulation['note'])
            <p>{{ $simulation['note'] }}</p>
        @elseif ($simulation['rows'] === [])
            <p class="text-warning-600 dark:text-warning-400">The LMS listed no eligible employees {{ $simulation['teams'] === [] ? '' : 'of these teams ' }}for this lead. Leads would go to the fallback.</p>
        @else
            <table class="w-full text-left">
                <thead class="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 pe-3 font-medium">Employee</th>
                        <th class="py-2 pe-3 font-medium">Capacity</th>
                        @if ($simulation['strategy'] === \App\Enums\DistributionStrategy::Weighted)
                            <th class="py-2 pe-3 text-end font-medium">Score S</th>
                            <th class="py-2 pe-3 text-end font-medium">Adjusted A</th>
                            <th class="py-2 pe-3 text-end font-medium">Chance</th>
                            <th class="py-2 text-end font-medium">{{ number_format($simulation['draws']) }} draws</th>
                        @else
                            <th class="py-2 font-medium">Next lead</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($simulation['rows'] as $row)
                        <tr>
                            <td class="py-2 pe-3">{{ $row['name'] }} <span class="text-xs text-gray-500">{{ $row['lms_employee_id'] }}</span></td>
                            <td class="py-2 pe-3">{{ $row['has_capacity'] ? 'Free' : 'Full or away' }}</td>
                            @if ($simulation['strategy'] === \App\Enums\DistributionStrategy::Weighted)
                                <td class="py-2 pe-3 text-end tabular-nums">{{ $row['score'] ?? '—' }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ $row['adjusted_score'] ?? '—' }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ $row['probability'] === null ? '—' : $row['probability'].'%' }}</td>
                                <td class="py-2 text-end tabular-nums">{{ $row['simulated_share'] === null ? '—' : $row['simulated_share'].'%' }}</td>
                            @else
                                <td class="py-2">{{ $row['is_next'] ? 'Next' : '' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if ($simulation['strategy'] === \App\Enums\DistributionStrategy::Weighted)
                <p class="text-xs text-gray-500 dark:text-gray-400">
                    Draws use a fixed seed ({{ $simulation['seed'] }}) and today's capacity, so the shares approach the chances.
                </p>
            @endif
        @endif
    @endif
</div>
