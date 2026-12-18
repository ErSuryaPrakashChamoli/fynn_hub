<x-filament-panels::page>
    <ol class="space-y-3">
        @foreach ($steps as $step)
            <li>
                <x-filament::section>
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <p class="font-medium">{{ $loop->iteration }}. {{ $step['title'] }}</p>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $step['detail'] }}</p>
                        </div>
                        @if ($step['done'])
                            <x-filament::badge color="success">Done</x-filament::badge>
                        @elseif ($step['url'] !== null)
                            <x-filament::button tag="a" :href="$step['url']" size="sm" color="gray">Open</x-filament::button>
                        @endif
                    </div>
                </x-filament::section>
            </li>
        @endforeach
    </ol>
</x-filament-panels::page>
