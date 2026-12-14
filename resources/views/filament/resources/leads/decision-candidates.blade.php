<div class="text-sm">
    <table class="w-full text-left">
        <thead class="text-xs text-gray-500 dark:text-gray-400">
            <tr>
                <th class="py-2 pe-3 font-medium">Employee</th>
                <th class="py-2 pe-3 text-end font-medium">Active / limit</th>
                <th class="py-2 pe-3 text-end font-medium">Today / limit</th>
                <th class="py-2 pe-3 text-end font-medium">Score</th>
                <th class="py-2 text-end font-medium">Chance</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ((array) $decision->candidates as $candidate)
                <tr @class(['font-semibold' => ($candidate['lms_employee_id'] ?? null) === $decision->requested_lms_employee_id])>
                    <td class="py-2 pe-3">
                        {{ $candidate['name'] ?? '' }} <span class="text-xs text-gray-500">{{ $candidate['lms_employee_id'] ?? '' }}</span>
                        @if (($candidate['available'] ?? true) === false)
                            <span class="text-xs text-gray-500">(away)</span>
                        @endif
                    </td>
                    <td class="py-2 pe-3 text-end tabular-nums">{{ $candidate['active_leads'] ?? 0 }} / {{ $candidate['max_active_leads'] ?? '∞' }}</td>
                    <td class="py-2 pe-3 text-end tabular-nums">{{ $candidate['assigned_today'] ?? 0 }} / {{ $candidate['daily_limit'] ?? '∞' }}</td>
                    <td class="py-2 pe-3 text-end tabular-nums">{{ $candidate['score'] ?? '—' }}</td>
                    <td class="py-2 text-end tabular-nums">{{ isset($candidate['probability']) ? $candidate['probability'].'%' : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
