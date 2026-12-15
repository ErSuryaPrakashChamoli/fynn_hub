@php
    /** @var \App\Services\Marketing\RenderedMessage $message */
    /** @var \App\Enums\MessagePurpose $purpose */
@endphp
<div class="space-y-3 text-sm">
    @if ($message->subject !== null)
        <p><span class="text-gray-500 dark:text-gray-400">Subject:</span> <span class="font-medium">{{ $message->subject }}</span></p>
    @endif
    <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
        @foreach (preg_split('/\R{2,}/', trim($message->body)) as $paragraph)
            <p class="mb-3 last:mb-0">{!! nl2br(e($paragraph)) !!}</p>
        @endforeach
    </div>
    @if ($purpose === \App\Enums\MessagePurpose::Marketing)
        <p class="text-xs text-gray-500 dark:text-gray-400">An unsubscribe link is added to every marketing message.</p>
    @endif
</div>
