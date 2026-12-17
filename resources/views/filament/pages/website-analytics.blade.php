<x-filament-panels::page>
    {{ $this->form }}

    @if ($website === null)
        <x-filament::section>
            <p class="text-sm text-gray-500 dark:text-gray-400">No website yet. Add one under Marketing → Websites and install its snippet.</p>
        </x-filament::section>
    @else
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            @foreach (['visitors' => 'Visitors', 'sessions' => 'Sessions', 'page_views' => 'Page views', 'form_submissions' => 'Forms sent'] as $key => $label)
                <x-filament::section>
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ number_format($totals[$key]) }}</div>
                </x-filament::section>
            @endforeach
        </div>

        @if ($totals['sessions'] === 0)
            <x-filament::section>
                <p class="text-sm text-gray-500 dark:text-gray-400">No visits in {{ $period }}. @if (! $website->last_event_at) The snippet has not reported anything yet: check that its tag is on the website's pages. @endif</p>
            </x-filament::section>
        @else
            <div class="grid gap-4 xl:grid-cols-2">
                @include('filament.website.table', ['heading' => 'Sources', 'description' => 'Where sessions came from: campaign tags of their first page, else the referring site', 'rows' => $sources, 'columns' => ['source' => 'Source', 'medium' => 'Medium', 'campaign' => 'Campaign', 'sessions' => 'Sessions', 'conversions' => 'Sent a form', 'conversion_rate' => 'Conversion rate']])
                @include('filament.website.table', ['heading' => 'Landing pages', 'description' => 'Where sessions started, and how many of them sent a form', 'rows' => $landingPages, 'columns' => ['path' => 'Page', 'sessions' => 'Sessions', 'conversions' => 'Sent a form', 'conversion_rate' => 'Conversion rate']])
                @include('filament.website.table', ['heading' => 'Pages', 'description' => $period, 'rows' => $pages, 'columns' => ['path' => 'Page', 'views' => 'Views', 'visitors' => 'Visitors']])
                @include('filament.website.table', ['heading' => 'Calls to action', 'description' => 'Clicks on elements marked data-fli-cta', 'rows' => $callsToAction, 'columns' => ['label' => 'Call to action', 'clicks' => 'Clicks', 'visitors' => 'Visitors']])
            </div>

            <x-filament::section heading="Forms" description="Sessions that started a form and sent it; the rest abandoned it">
                @if ($forms->isEmpty())
                    <p class="text-sm text-gray-500 dark:text-gray-400">No form use recorded. Forms are named by data-fli-form, their id or their name.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pe-3 font-medium">Form</th>
                                    <th class="py-2 pe-3 text-end font-medium">Started</th>
                                    <th class="py-2 pe-3 text-end font-medium">Sent</th>
                                    <th class="py-2 pe-3 text-end font-medium">Abandoned</th>
                                    <th class="py-2 pe-3 font-medium">Most left at</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($forms as $form)
                                    <tr>
                                        <td class="py-2 pe-3">{{ $form['form'] }}</td>
                                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($form['started']) }}</td>
                                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($form['submitted']) }}</td>
                                        <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($form['abandoned']) }}{{ $form['abandonment_rate'] === null ? '' : ' ('.number_format($form['abandonment_rate'], 1).'%)' }}</td>
                                        <td class="py-2 pe-3 text-gray-600 dark:text-gray-300">{{ collect($form['last_fields'])->map(fn (int $times, string $field): string => "{$field} ({$times})")->implode(', ') ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>

            <x-filament::section heading="Devices" description="Sessions per device">
                <p class="text-sm">{{ collect($devices)->map(fn (int $sessions, string $device): string => ucfirst($device).': '.number_format($sessions))->implode(' · ') }}</p>
            </x-filament::section>
        @endif

        @if ($googleAnalytics !== null)
            @include('filament.website.google-analytics', ['figures' => $googleAnalytics, 'period' => $period])
        @endif

        @foreach ($funnels as $funnel)
            <x-filament::section :heading="'Funnel: '.$funnel['name']" description="Visitors reaching each step after the one before it">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                            <tr>
                                <th class="py-2 pe-3 font-medium">Step</th>
                                <th class="py-2 pe-3 text-end font-medium">Visitors</th>
                                <th class="py-2 pe-3 text-end font-medium">From previous</th>
                                <th class="py-2 pe-3 text-end font-medium">From first</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($funnel['steps'] as $index => $step)
                                <tr>
                                    <td class="py-2 pe-3">{{ $index + 1 }}. {{ $step['label'] }} @if ($step['label'] !== $step['goal'])<span class="text-xs text-gray-500 dark:text-gray-400">· {{ $step['goal'] }}</span>@endif</td>
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($step['visitors']) }}</td>
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ $step['from_previous'] === null ? '—' : number_format($step['from_previous'], 1).'%' }}</td>
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ $step['from_start'] === null ? '—' : number_format($step['from_start'], 1).'%' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endforeach

        @foreach ($experiments as $item)
            <x-filament::section :heading="'Experiment: '.$item['experiment']->name" :description="$item['experiment']->status->getLabel().' · all visitors since it started'">
                @include('filament.website.experiment-results', ['experiment' => $item['experiment'], 'results' => $item['results'], 'minimum' => $minimum, 'significance' => $significance])
            </x-filament::section>
        @endforeach
    @endif

    @isset($provenance)
        <x-report-provenance :sources="$provenance" />
    @endisset
</x-filament-panels::page>
