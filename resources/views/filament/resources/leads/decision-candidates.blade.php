<div class="text-sm">
    <table class="fh-table">
        <thead>
            <tr>
                <th>Employee</th>
                <th class="text-end">Active / limit</th>
                <th class="text-end">Today / limit</th>
                <th class="text-end">Score</th>
                <th class="text-end">Chance</th>
            </tr>
        </thead>
        <tbody>
            @foreach ((array) $decision->candidates as $candidate)
                <tr @class(['font-semibold' => ($candidate['lms_employee_id'] ?? null) === $decision->requested_lms_employee_id])>
                    <td>
                        {{ $candidate['name'] ?? '' }} <span class="text-xs text-gray-500">{{ $candidate['lms_employee_id'] ?? '' }}</span>
                        @if (($candidate['available'] ?? true) === false)
                            <span class="text-xs text-gray-500">(away)</span>
                        @endif
                    </td>
                    <td class="text-end tabular-nums">{{ $candidate['active_leads'] ?? 0 }} / {{ $candidate['max_active_leads'] ?? '∞' }}</td>
                    <td class="text-end tabular-nums">{{ $candidate['assigned_today'] ?? 0 }} / {{ $candidate['daily_limit'] ?? '∞' }}</td>
                    <td class="text-end tabular-nums">{{ $candidate['score'] ?? '—' }}</td>
                    <td class="text-end tabular-nums">{{ isset($candidate['probability']) ? $candidate['probability'].'%' : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
