@props(['sources'])

<p class="text-xs text-gray-500 dark:text-gray-400 print:text-black">
    @foreach ($sources as $source)
        {{ $source['label'] }}: {{ $source['as_of'] ?? 'no data yet' }}@if (! $loop->last) · @endif
    @endforeach
    · <a href="{{ \App\Filament\Pages\MetricDefinitions::getUrl() }}" class="underline print:hidden">How these figures are worked out</a>
</p>
