@php
    $timezone = \App\Support\Tenancy\TenantContext::timezone();
@endphp
<div class="overflow-x-auto">
    <table class="fh-table">
        <thead>
            <tr>
                <th>As of</th>
                @foreach ($labels as $label)
                    <th class="text-end">{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($insights as $insight)
                <tr>
                    <td>
                        <div class="font-medium whitespace-nowrap">{{ $insight->as_of->format('d M Y') }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400">
                            {{ ucfirst($insight->source->describe($platform)) }}@if ($insight->recordedBy) · {{ $insight->recordedBy->name }}@endif
                        </div>
                        @if (filled($insight->note))
                            <div class="text-xs">{{ $insight->note }}</div>
                        @endif
                    </td>
                    @foreach (array_keys($labels) as $figure)
                        <td class="text-end tabular-nums">{{ $insight->{$figure} === null ? '—' : number_format($insight->{$figure}) }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
