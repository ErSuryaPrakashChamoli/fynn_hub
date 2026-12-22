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
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>{{ $dimension->getLabel() }}</th>
                            @foreach ($metrics as $label)
                                <th class="text-end">{{ $label }}</th>
                            @endforeach
                            <th class="text-end">Qualified rate</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>{{ $row['group'] }}</td>
                                @foreach (array_keys($metrics) as $metric)
                                    <td class="text-end tabular-nums">
                                        {{ $metric === 'disbursed_amount' ? \Illuminate\Support\Number::currency($row[$metric], $currency, 'en_IN') : number_format($row[$metric], 2) }}
                                    </td>
                                @endforeach
                                <td class="text-end tabular-nums">{{ $row['leads'] > 0 ? number_format($row['qualified'] / $row['leads'] * 100, 1).'%' : '—' }}</td>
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
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>{{ $dimension->getLabel() }}</th>
                            @foreach ($models as $option)
                                <th class="text-end">{{ $option->getLabel() }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($comparison as $row)
                            <tr>
                                <td>{{ $row['group'] }}</td>
                                @foreach ($models as $option)
                                    <td class="text-end tabular-nums">{{ number_format($row[$option->value], 2) }}</td>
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
