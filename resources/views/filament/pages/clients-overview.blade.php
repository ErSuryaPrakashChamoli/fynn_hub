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
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>{{ $label }}</th>
                            <th class="text-end">Leads received</th>
                            <th class="text-end">Accepted by LMS</th>
                            <th class="text-end">Approved</th>
                            <th class="text-end">Disbursed</th>
                            @if ($modules['ads'])
                                <th class="text-end">Ad spend</th>
                                <th class="text-end">CPL</th>
                            @endif
                            @if ($modules['delivery'])
                                <th class="text-end">Delivered / promised</th>
                                <th class="text-end">Overdue</th>
                            @endif
                            @if ($modules['social'])
                                <th class="text-end">Posts published</th>
                            @endif
                            @if ($modules['marketing'])
                                <th class="text-end">Messages sent</th>
                            @endif
                            <th class="text-end">Open requests</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td class="whitespace-nowrap font-medium">{{ $row['workspace'] }}</td>
                                @foreach (['received', 'delivered', 'approved', 'disbursed'] as $column)
                                    <td class="text-end tabular-nums">{{ number_format($row[$column]) }}</td>
                                @endforeach
                                @if ($modules['ads'])
                                    <td class="text-end tabular-nums whitespace-nowrap">{{ $money($row['spend']) }}</td>
                                    <td class="text-end tabular-nums whitespace-nowrap">{{ $money($row['cost_per_lead']) }}</td>
                                @endif
                                @if ($modules['delivery'])
                                    <td class="text-end tabular-nums">{{ number_format($row['done']) }} / {{ number_format($row['committed']) }}</td>
                                    <td class="text-end tabular-nums {{ $row['overdue'] > 0 ? 'text-danger-600' : '' }}">{{ number_format($row['overdue']) }}</td>
                                @endif
                                @if ($modules['social'])
                                    <td class="text-end tabular-nums">{{ number_format($row['posts']) }}</td>
                                @endif
                                @if ($modules['marketing'])
                                    <td class="text-end tabular-nums">{{ number_format($row['messages']) }}</td>
                                @endif
                                <td class="text-end tabular-nums">{{ number_format($row['open_requests']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-report-provenance :sources="$provenance" />
</x-filament-panels::page>
