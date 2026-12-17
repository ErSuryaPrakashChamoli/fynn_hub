@php
    $rows = $this->speedChecks();
    $timezone = \App\Support\Tenancy\TenantContext::timezone();
    $seconds = fn (?int $ms): string => $ms === null ? '—' : number_format($ms / 1000, 1).' s';
    $milliseconds = fn (?int $ms): string => $ms === null ? '—' : number_format($ms).' ms';
    $shift = fn (?float $cls): string => $cls === null ? '—' : number_format($cls, 2);
    $verdict = fn (?string $category): ?string => match ($category) {
        'FAST' => 'Good',
        'AVERAGE' => 'Needs improvement',
        'SLOW' => 'Poor',
        default => null,
    };
@endphp
@if (collect($rows)->every(fn (array $row): bool => $row['completed'] === null && $row['latest'] === null))
    <p class="text-sm text-gray-500 dark:text-gray-400">No speed check yet. Check speed to measure the home page through Google PageSpeed Insights.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="text-xs text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="py-2 pe-3 font-medium">Device</th>
                    <th class="py-2 pe-3 text-end font-medium">Score</th>
                    <th class="py-2 pe-3 text-end font-medium">Largest paint</th>
                    <th class="py-2 pe-3 text-end font-medium">Layout shift</th>
                    <th class="py-2 pe-3 text-end font-medium">Blocking time</th>
                    <th class="py-2 pe-3 text-end font-medium">First paint</th>
                    <th class="py-2 pe-3 font-medium">Real visitors</th>
                    <th class="py-2 pe-3 font-medium">Checked</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($rows as $row)
                    @php
                        $check = $row['completed'];
                        $latest = $row['latest'];
                    @endphp
                    <tr>
                        <td class="py-2 pe-3 font-medium">{{ $row['strategy'] }}</td>
                        @if ($check === null)
                            <td class="py-2 pe-3 text-gray-500 dark:text-gray-400" colspan="6">Not measured yet</td>
                        @else
                            <td @class([
                                'py-2 pe-3 text-end tabular-nums font-medium',
                                'text-success-600 dark:text-success-400' => $check->performance_score >= 90,
                                'text-warning-600 dark:text-warning-400' => $check->performance_score >= 50 && $check->performance_score < 90,
                                'text-danger-600 dark:text-danger-400' => $check->performance_score !== null && $check->performance_score < 50,
                            ])>{{ $check->performance_score === null ? '—' : $check->performance_score.' / 100' }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ $seconds($check->lab_lcp_ms) }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ $shift($check->lab_cls) }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ $milliseconds($check->lab_tbt_ms) }}</td>
                            <td class="py-2 pe-3 text-end tabular-nums">{{ $seconds($check->lab_fcp_ms) }}</td>
                            <td class="py-2 pe-3">
                                @if ($check->field_scope === null)
                                    <span class="text-gray-500 dark:text-gray-400">Too few visits for Google to report</span>
                                @else
                                    <div>{{ $verdict($check->field_category) ?? '—' }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">
                                        Largest paint {{ $seconds($check->field_lcp_ms) }} · response {{ $milliseconds($check->field_inp_ms) }} · shift {{ $shift($check->field_cls) }}
                                        · {{ $check->field_scope === 'origin' ? 'whole site' : 'this page' }}, last 28 days
                                    </div>
                                @endif
                            </td>
                        @endif
                        <td class="py-2 pe-3 whitespace-nowrap">
                            {{ $check?->checked_at?->setTimezone($timezone)->format('d M Y, H:i') ?? '—' }}
                            @if ($latest !== null && $latest->isNot($check))
                                <div @class([
                                    'text-xs',
                                    'text-danger-600 dark:text-danger-400' => $latest->status === \App\Enums\SeoSpeedCheckStatus::Failed,
                                    'text-gray-500 dark:text-gray-400' => $latest->status !== \App\Enums\SeoSpeedCheckStatus::Failed,
                                ])>
                                    {{ $latest->status->getLabel() }}{{ $latest->checked_at === null ? '' : ' '.$latest->checked_at->setTimezone($timezone)->format('d M Y, H:i') }}{{ $latest->error === null ? '' : ': '.$latest->error }}
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Lab figures from Google Lighthouse on the home page; real visitors from the Chrome UX Report when Google has enough of them.</p>
@endif
