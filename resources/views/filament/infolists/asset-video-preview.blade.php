@php
    $library = app(\App\Services\Content\AssetLibrary::class);
    $preview = $library->videoPreviewUrl($getRecord());
    $poster = $library->previewUrl($getRecord());
@endphp
@if ($preview !== null)
    <video controls preload="metadata" src="{{ $preview }}" @if ($poster !== null) poster="{{ $poster }}" @endif class="max-h-80 w-full rounded-lg bg-black"></video>
@elseif ($poster !== null)
    <img src="{{ $poster }}" alt="" class="max-h-80 rounded-lg" />
@else
    <p class="text-sm text-gray-500 dark:text-gray-400">No preview yet.</p>
@endif
