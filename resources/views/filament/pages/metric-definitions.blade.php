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
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="w-48 py-2 pe-3 font-medium">Metric</th>
                            <th class="py-2 pe-3 font-medium">What it counts and how</th>
                            <th class="w-44 py-2 pe-3 font-medium">Data</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($metrics as $metric)
                            <tr id="metric-{{ $metric->value }}" class="align-top">
                                <td class="py-2 pe-3 font-medium">{{ $metric->getLabel() }}</td>
                                <td class="py-2 pe-3 text-gray-600 dark:text-gray-300">{{ $metric->getDescription() }}</td>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $metric->source()->getLabel() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
