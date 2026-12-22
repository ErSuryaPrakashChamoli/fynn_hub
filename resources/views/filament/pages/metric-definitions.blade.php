<x-filament-panels::page>
    <x-filament::section heading="Where the data comes from" description="Times are in the organisation's timezone. Figures can only be as recent as their data.">
        <dl class="grid gap-4 text-sm md:grid-cols-2">
            @foreach ($sources as $source)
                <div id="source-{{ $source['source']->value }}">
                    <dt class="font-medium">{{ $source['source']->getLabel() }}</dt>
                    <dd class="text-gray-600 dark:text-gray-300">{{ $source['source']->getDescription() }}</dd>
                    <dd class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $source['label'] }}: {{ $source['as_of'] ?? 'no data yet' }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    @foreach ($areas as $area => $metrics)
        <x-filament::section :heading="$area">
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th class="w-48">Metric</th>
                            <th>What it counts and how</th>
                            <th class="w-44">Data</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($metrics as $metric)
                            <tr id="metric-{{ $metric->value }}" class="align-top">
                                <td class="font-medium">{{ $metric->getLabel() }}</td>
                                <td class="text-gray-600 dark:text-gray-300">{{ $metric->getDescription() }}</td>
                                <td class="whitespace-nowrap">{{ $metric->source()->getLabel() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
