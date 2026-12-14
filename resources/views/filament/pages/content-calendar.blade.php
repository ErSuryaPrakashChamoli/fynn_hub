<x-filament-panels::page>
    {{ $this->form }}

    <x-filament::section :heading="$month">
        <div class="overflow-x-auto">
            <div class="grid min-w-[56rem] grid-cols-7 gap-px rounded-lg bg-gray-200 text-sm dark:bg-white/10">
                @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday)
                    <div class="bg-gray-50 px-2 py-1 text-xs font-medium text-gray-500 dark:bg-gray-900 dark:text-gray-400">{{ $weekday }}</div>
                @endforeach

                @foreach ($weeks as $week)
                    @foreach ($week as $day)
                        <div @class([
                            'min-h-28 p-2 align-top',
                            'bg-white dark:bg-gray-900' => $day['inMonth'],
                            'bg-gray-50 text-gray-400 dark:bg-gray-950 dark:text-gray-600' => ! $day['inMonth'],
                        ])>
                            <div @class(['mb-1 text-xs', 'font-semibold text-primary-600 dark:text-primary-400' => $day['isToday']])>{{ $day['date']->format('j') }}</div>
                            <ul class="space-y-1">
                                @foreach ($day['items'] as $item)
                                    <li>
                                        <a href="{{ $this->itemUrl($item) }}" class="block truncate rounded px-1.5 py-0.5 text-xs hover:underline" title="{{ $item->title }} · {{ $item->workspace?->name }} · {{ $item->stage->getLabel() }}">
                                            <x-filament::badge :color="$item->stage->getColor()" size="sm" class="max-w-full">
                                                <span class="truncate">{{ $item->title }}</span>
                                            </x-filament::badge>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                @endforeach
            </div>
        </div>

        <div class="mt-4 flex flex-wrap gap-2 text-xs">
            @foreach ($stages as $stage)
                <x-filament::badge :color="$stage->getColor()" size="sm">{{ $stage->getLabel() }}</x-filament::badge>
            @endforeach
        </div>
    </x-filament::section>

    @if ($unscheduled->isNotEmpty())
        <x-filament::section heading="Not scheduled yet" description="Active content without a planned publication date">
            <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
                @foreach ($unscheduled as $item)
                    <li class="flex items-center justify-between gap-3 py-2">
                        <a href="{{ $this->itemUrl($item) }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $item->title }}</a>
                        <span class="flex items-center gap-2">
                            <span class="text-gray-500 dark:text-gray-400">{{ $item->workspace?->name }}</span>
                            <x-filament::badge :color="$item->stage->getColor()" size="sm">{{ $item->stage->getLabel() }}</x-filament::badge>
                        </span>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</x-filament-panels::page>
