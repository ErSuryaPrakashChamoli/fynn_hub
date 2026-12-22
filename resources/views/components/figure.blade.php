@props(['label', 'value', 'boxed' => true])
{{-- One headline figure: its label, the number and, in the slot, a line of context. --}}
<div {{ $attributes->class(['fh-figure', 'fh-figure-boxed' => $boxed]) }}>
    <div class="fh-figure-label">{{ $label }}</div>
    <div class="fh-figure-value">{{ $value }}</div>
    @if ($slot->isNotEmpty())
        <div class="fh-figure-note">{{ $slot }}</div>
    @endif
</div>
