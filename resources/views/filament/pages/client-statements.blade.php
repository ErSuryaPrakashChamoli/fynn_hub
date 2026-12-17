<x-filament-panels::page>
    <x-report-print-styles />

    {{ $this->form }}

    @if ($statement === null)
        <x-filament::section>
            <p class="text-sm text-gray-500 dark:text-gray-400">Choose a client and a period that ends after it starts.</p>
        </x-filament::section>
    @else
        @php
            $money = fn (float $amount): string => \Illuminate\Support\Number::currency($amount, $statement['currency'], 'en_IN');
            $cell = 'py-2 pe-3 text-end tabular-nums whitespace-nowrap';
        @endphp

        <x-filament::section
            :heading="'Statement of account: '.$workspace->name"
            :description="($seller ? $seller.' · ' : '').$from->format('d M Y').' to '.$to->format('d M Y').' · in '.$statement['currency']"
        >
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Date</th>
                            <th class="py-2 pe-3 font-medium">Entry</th>
                            <th class="py-2 pe-3 font-medium">Reference</th>
                            <th class="py-2 pe-3 font-medium">Details</th>
                            <th class="py-2 pe-3 text-end font-medium">Charged</th>
                            <th class="py-2 pe-3 text-end font-medium">Paid or credited</th>
                            <th class="py-2 pe-3 text-end font-medium">Balance</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        <tr>
                            <td class="py-2 pe-3 whitespace-nowrap">{{ $from->format('d M Y') }}</td>
                            <td class="py-2 pe-3" colspan="5">Balance brought forward</td>
                            <td class="{{ $cell }}">{{ $money($statement['opening']) }}</td>
                        </tr>
                        @foreach ($statement['entries'] as $entry)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $entry['date']->format('d M Y') }}</td>
                                <td class="py-2 pe-3">{{ $entry['kind'] }}</td>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $entry['reference'] }}</td>
                                <td class="py-2 pe-3">{{ $entry['description'] }}</td>
                                <td class="{{ $cell }}">{{ $entry['debit'] > 0 ? $money($entry['debit']) : '' }}</td>
                                <td class="{{ $cell }}">{{ $entry['credit'] > 0 ? $money($entry['credit']) : '' }}</td>
                                <td class="{{ $cell }}">{{ $money($entry['balance']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="border-t-2 border-gray-300 font-semibold dark:border-white/20">
                        <tr>
                            <td class="py-2 pe-3 whitespace-nowrap">{{ $to->format('d M Y') }}</td>
                            <td class="py-2 pe-3" colspan="5">{{ $statement['closing'] < 0 ? 'In credit' : 'Balance owed' }}</td>
                            <td class="{{ $cell }}">{{ $money($statement['closing']) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section heading="What is owed, by age" :description="'Days past the due date on '.$to->format('d M Y').'.'">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            @foreach ($buckets as $key => $label)
                                @if ($key !== 'credit' || $statement['ageing']['credit'] != 0)
                                    <th class="py-2 pe-3 text-end font-medium">{{ $label }}</th>
                                @endif
                            @endforeach
                            <th class="py-2 pe-3 text-end font-medium">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            @foreach ($buckets as $key => $label)
                                @if ($key !== 'credit' || $statement['ageing']['credit'] != 0)
                                    <td class="{{ $cell }} {{ in_array($key, ['days_61_90', 'over_90'], true) && $statement['ageing'][$key] > 0 ? 'text-danger-600' : '' }}">{{ $money($statement['ageing'][$key]) }}</td>
                                @endif
                            @endforeach
                            <td class="{{ $cell }} font-semibold">{{ $money($statement['closing']) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            @if ($statement['outstanding'] !== [])
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pe-3 font-medium">Unpaid invoice</th>
                                <th class="py-2 pe-3 font-medium">Issued</th>
                                <th class="py-2 pe-3 font-medium">Due</th>
                                <th class="py-2 pe-3 text-end font-medium">Days overdue</th>
                                <th class="py-2 pe-3 text-end font-medium">Unpaid</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($statement['outstanding'] as $invoice)
                                <tr>
                                    <td class="py-2 pe-3 whitespace-nowrap">{{ $invoice['number'] }}</td>
                                    <td class="py-2 pe-3 whitespace-nowrap">{{ $invoice['issue_date']->format('d M Y') }}</td>
                                    <td class="py-2 pe-3 whitespace-nowrap">{{ $invoice['due_date']?->format('d M Y') ?? '—' }}</td>
                                    <td class="{{ $cell }}">{{ $invoice['days_overdue'] > 0 ? $invoice['days_overdue'] : '—' }}</td>
                                    <td class="{{ $cell }}">{{ $money($invoice['balance']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
