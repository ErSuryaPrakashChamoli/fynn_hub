@php
    $timezone = \App\Support\Tenancy\TenantContext::timezone();
@endphp
<div class="overflow-x-auto">
    <table class="w-full text-left text-sm">
        <thead class="text-xs text-gray-500 dark:text-gray-400">
            <tr>
                <th class="py-2 pe-3 font-medium">As of</th>
                @foreach ($labels as $label)
                    <th class="py-2 pe-3 text-right font-medium">{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($insights as $insight)
                <tr>
                    <td class="py-2 pe-3">
                        <div class="font-medium whitespace-nowrap">{{ $insight->as_of->format('d M Y') }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400">
                            {{ ucfirst($insight->source->describe($platform)) }}@if ($insight->recordedBy) · {{ $insight->recordedBy->name }}@endif
                        </div>
                        @if (filled($insight->note))
                            <div class="text-xs">{{ $insight->note }}</div>
                        @endif
                    </td>
                    @foreach (array_keys($labels) as $figure)
                        <td class="py-2 pe-3 text-right tabular-nums">{{ $insight->{$figure} === null ? '—' : number_format($insight->{$figure}) }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
