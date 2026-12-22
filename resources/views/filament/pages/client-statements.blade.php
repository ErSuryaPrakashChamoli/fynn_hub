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
            $cell = 'text-end tabular-nums whitespace-nowrap';
        @endphp

        <x-filament::section
            :heading="'Statement of account: '.$workspace->name"
            :description="($seller ? $seller.' · ' : '').$from->format('d M Y').' to '.$to->format('d M Y').' · in '.$statement['currency']"
        >
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Entry</th>
                            <th>Reference</th>
                            <th>Details</th>
                            <th class="text-end">Charged</th>
                            <th class="text-end">Paid or credited</th>
                            <th class="text-end">Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="whitespace-nowrap">{{ $from->format('d M Y') }}</td>
                            <td colspan="5">Balance brought forward</td>
                            <td class="{{ $cell }}">{{ $money($statement['opening']) }}</td>
                        </tr>
                        @foreach ($statement['entries'] as $entry)
                            <tr>
                                <td class="whitespace-nowrap">{{ $entry['date']->format('d M Y') }}</td>
                                <td>{{ $entry['kind'] }}</td>
                                <td class="whitespace-nowrap">{{ $entry['reference'] }}</td>
                                <td>{{ $entry['description'] }}</td>
                                <td class="{{ $cell }}">{{ $entry['debit'] > 0 ? $money($entry['debit']) : '' }}</td>
                                <td class="{{ $cell }}">{{ $entry['credit'] > 0 ? $money($entry['credit']) : '' }}</td>
                                <td class="{{ $cell }}">{{ $money($entry['balance']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td class="whitespace-nowrap">{{ $to->format('d M Y') }}</td>
                            <td colspan="5">{{ $statement['closing'] < 0 ? 'In credit' : 'Balance owed' }}</td>
                            <td class="{{ $cell }}">{{ $money($statement['closing']) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section heading="What is owed, by age" :description="'Days past the due date on '.$to->format('d M Y').'.'">
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            @foreach ($buckets as $key => $label)
                                @if ($key !== 'credit' || $statement['ageing']['credit'] != 0)
                                    <th class="text-end">{{ $label }}</th>
                                @endif
                            @endforeach
                            <th class="text-end">Total</th>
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
                    <table class="fh-table">
                        <thead>
                            <tr>
                                <th>Unpaid invoice</th>
                                <th>Issued</th>
                                <th>Due</th>
                                <th class="text-end">Days overdue</th>
                                <th class="text-end">Unpaid</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($statement['outstanding'] as $invoice)
                                <tr>
                                    <td class="whitespace-nowrap">{{ $invoice['number'] }}</td>
                                    <td class="whitespace-nowrap">{{ $invoice['issue_date']->format('d M Y') }}</td>
                                    <td class="whitespace-nowrap">{{ $invoice['due_date']?->format('d M Y') ?? '—' }}</td>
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
