<x-filament-panels::page>
    {{ $this->form }}

    @php
        $currency = \App\Support\Tenancy\TenantContext::currency();
    @endphp

    <x-filament::section :heading="$model->getLabel().' · by '.strtolower($dimension->getLabel())" :description="$range.' · leads received in this period; each lead is shared between its touchpoints (submissions), so figures can have decimals'">
        @if ($rows->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No leads in this period.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">{{ $dimension->getLabel() }}</th>
                            @foreach ($metrics as $label)
                                <th class="py-2 pe-3 text-end font-medium">{{ $label }}</th>
                            @endforeach
                            <th class="py-2 text-end font-medium">Qualified rate</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="py-2 pe-3">{{ $row['group'] }}</td>
                                @foreach (array_keys($metrics) as $metric)
                                    <td class="py-2 pe-3 text-end tabular-nums">
                                        {{ $metric === 'disbursed_amount' ? \Illuminate\Support\Number::currency($row[$metric], $currency, 'en_IN') : number_format($row[$metric], 2) }}
                                    </td>
                                @endforeach
                                <td class="py-2 text-end tabular-nums">{{ $row['leads'] > 0 ? number_format($row['qualified'] / $row['leads'] * 100, 1).'%' : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Leads under each model" description="How much credit each group gets depending on the model. Large differences mean people come back through different channels before converting.">
        @if ($comparison->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No leads in this period.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">{{ $dimension->getLabel() }}</th>
                            @foreach ($models as $option)
                                <th class="py-2 pe-3 text-end font-medium">{{ $option->getLabel() }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($comparison as $row)
                            <tr>
                                <td class="py-2 pe-3">{{ $row['group'] }}</td>
                                @foreach ($models as $option)
                                    <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row[$option->value], 2) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @isset($provenance)
        <x-report-provenance :sources="$provenance" />
    @endisset
</x-filament-panels::page>
