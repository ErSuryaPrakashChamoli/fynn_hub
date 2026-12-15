<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    @php
        $money = fn (array $amounts): string => $amounts === [] ? '—' : collect($amounts)->map(fn (?float $amount, string $currency): string => $amount === null ? '—' : \Illuminate\Support\Number::currency($amount, $currency, 'en_IN'))->implode(' · ');
    @endphp

    <x-filament::section :heading="$month" description="Leads are counted by the day they arrived; open requests are as of now.">
        @if ($rows->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No {{ strtolower($label) }}s to show.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">{{ $label }}</th>
                            <th class="py-2 pe-3 text-end font-medium">Leads received</th>
                            <th class="py-2 pe-3 text-end font-medium">Accepted by LMS</th>
                            <th class="py-2 pe-3 text-end font-medium">Approved</th>
                            <th class="py-2 pe-3 text-end font-medium">Disbursed</th>
                            @if ($modules['ads'])
                                <th class="py-2 pe-3 text-end font-medium">Ad spend</th>
                                <th class="py-2 pe-3 text-end font-medium">CPL</th>
                            @endif
                            @if ($modules['delivery'])
                                <th class="py-2 pe-3 text-end font-medium">Delivered / promised</th>
                                <th class="py-2 pe-3 text-end font-medium">Overdue</th>
                            @endif
                            @if ($modules['social'])
                                <th class="py-2 pe-3 text-end font-medium">Posts published</th>
                            @endif
                            @if ($modules['marketing'])
                                <th class="py-2 pe-3 text-end font-medium">Messages sent</th>
                            @endif
                            <th class="py-2 pe-3 text-end font-medium">Open requests</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap font-medium">{{ $row['workspace'] }}</td>
                                @foreach (['received', 'delivered', 'approved', 'disbursed'] as $column)
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row[$column]) }}</td>
                                @endforeach
                                @if ($modules['ads'])
                                    <td class="py-2 pe-3 text-end tabular-nums whitespace-nowrap">{{ $money($row['spend']) }}</td>
                                    <td class="py-2 pe-3 text-end tabular-nums whitespace-nowrap">{{ $money($row['cost_per_lead']) }}</td>
                                @endif
                                @if ($modules['delivery'])
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['done']) }} / {{ number_format($row['committed']) }}</td>
                                    <td class="py-2 pe-3 text-end tabular-nums {{ $row['overdue'] > 0 ? 'text-danger-600' : '' }}">{{ number_format($row['overdue']) }}</td>
                                @endif
                                @if ($modules['social'])
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['posts']) }}</td>
                                @endif
                                @if ($modules['marketing'])
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['messages']) }}</td>
                                @endif
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['open_requests']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
