<x-filament-panels::page>
    @php
        $cell = 'py-2 pe-3 text-end tabular-nums whitespace-nowrap';
    @endphp

    <x-filament::section
        :heading="$months === null ? 'Personal data is kept' : 'Erased after '.$months.' months without activity'"
        :description="match (true) {
            $months === null => 'Until someone asks for its erasure, which you do on one of their leads.',
            $isOn => 'Every night, the personal data of people you have had no activity with since then is erased.',
            default => 'Not switched on: nothing is erased yet. Check what the period would erase, then switch it on.',
        }"
    >
        <x-slot name="afterHeader">
            <x-filament::badge :color="$isOn ? 'success' : ($months === null ? 'gray' : 'warning')">{{ $isOn ? 'On' : ($months === null ? 'Off' : 'Not switched on') }}</x-filament::badge>
        </x-slot>

        <dl class="flex flex-wrap gap-x-8 gap-y-2 text-sm">
            @foreach (array_filter([
                'No activity since' => $report['cutoff'] ?? null,
                'Switched on' => $switchedOn === null ? null : $switchedOn.($switchedOnBy === null ? '' : ' by '.$switchedOnBy),
                'Last erased' => $lastRun === null ? null : $lastRunOn.': '.number_format($lastRun->properties['people']).' people',
            ]) as $label => $value)
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="font-medium">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    @if ($report !== null)
        <x-filament::section :heading="$isOn ? 'Due in the coming night' : 'What it would erase now'" :description="'Counted at '.$report['counted_at'].'. Looking at it changes nothing.'">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">People first recorded in</th>
                            <th class="py-2 pe-3 text-end font-medium">People</th>
                            <th class="py-2 pe-3 text-end font-medium">Their leads</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($report['years'] as $row)
                            <tr>
                                <td class="py-2 pe-3">{{ $row['year'] }}</td>
                                <td class="{{ $cell }}">{{ number_format($row['people']) }}</td>
                                <td class="{{ $cell }}">{{ number_format($row['leads']) }}</td>
                            </tr>
                        @endforeach
                        <tr class="font-medium">
                            <td class="py-2 pe-3">Total</td>
                            <td class="{{ $cell }}">{{ number_format($report['people']) }}</td>
                            <td class="{{ $cell }}">{{ number_format($report['leads']) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            @if ($report['open_leads'] > 0)
                <p class="mt-4 text-sm text-warning-600 dark:text-warning-400">{{ number_format($report['open_leads']) }} of these leads have no outcome from the LMS yet. Check them in the downloaded list before you switch this on.</p>
            @endif

            @if ($report['import_rows'] + $report['uploads'] + $report['requests'] > 0)
                <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
                    Also the details in what came in before then and never became a lead: {{ number_format($report['import_rows']) }} failed spreadsheet rows, {{ number_format($report['uploads']) }} uploaded files that were never imported and {{ number_format($report['requests']) }} requests.
                </p>
            @endif
        </x-filament::section>
    @endif

    <x-filament::section heading="How it works" collapsible>
        <ul class="list-disc space-y-2 ps-5 text-sm">
            <li>A person is due when nothing has happened for the whole period: no enquiry, no step in the history of any of their leads, no news from the LMS, no consent given or withdrawn, no reply to a message and no link followed.</li>
            <li>Their name, mobile, email, form answers and everything else that identifies them are erased, as when they ask for it themselves. This cannot be undone.</li>
            <li>The leads stay without personal data, so reports keep their counts. Every person erased is in the audit log, with the references of their leads and LMS records.</li>
            <li>Copies in the LMS, the website and ad platforms are not touched. They follow their own retention.</li>
        </ul>
    </x-filament::section>
</x-filament-panels::page>
