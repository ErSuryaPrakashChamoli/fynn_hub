<x-filament-panels::page>
    @php($done = collect($steps)->where('done', true)->count())

    <x-filament::section :heading="$done.' of '.count($steps).' steps done'">
        <div class="h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10" aria-hidden="true">
            <div class="h-full rounded-full bg-primary-600 dark:bg-primary-500" style="width: {{ count($steps) === 0 ? 0 : round($done / count($steps) * 100) }}%"></div>
        </div>

        <ol class="mt-3 divide-y divide-gray-100 dark:divide-white/5">
            @foreach ($steps as $step)
                <li class="flex flex-wrap items-center justify-between gap-4 py-4 last:pb-0">
                    <div class="flex min-w-0 flex-1 items-start gap-4">
                        @if ($step['done'])
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-success-50 text-success-600 dark:bg-success-400/10 dark:text-success-400">
                                <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::Check" class="size-4" />
                            </span>
                        @else
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary-50 text-sm font-semibold text-primary-700 tabular-nums dark:bg-primary-400/10 dark:text-primary-300">{{ $loop->iteration }}</span>
                        @endif
                        <div>
                            <p class="text-sm font-medium">{{ $step['title'] }}</p>
                            <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ $step['detail'] }}</p>
                        </div>
                    </div>
                    @if ($step['done'])
                        <x-filament::badge color="success">Done</x-filament::badge>
                    @elseif ($step['url'] !== null)
                        <x-filament::button tag="a" :href="$step['url']" size="sm">Open</x-filament::button>
                    @endif
                </li>
            @endforeach
        </ol>
    </x-filament::section>
</x-filament-panels::page>
