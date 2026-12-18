<x-filament-panels::page>
    <div class="grid gap-6 md:grid-cols-2 xl:grid-cols-4">
        @foreach ($checks as $item)
            <x-filament::section :heading="$item['integration']->getLabel()" compact>
                <x-slot name="afterHeader">
                    <x-filament::badge :color="$item['color']">
                        {{ $item['check']?->status?->getLabel() ?? 'Not checked' }}
                    </x-filament::badge>
                </x-slot>

                @if ($item['check'])
                    <p class="text-sm text-gray-700 dark:text-gray-200">{{ $item['check']->message ?: '—' }}</p>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        Checked {{ $item['check']->checked_at->diffForHumans() }}
                        @if ($item['check']->latency_ms !== null)
                            · {{ number_format($item['check']->latency_ms) }} ms
                        @endif
                    </p>
                @else
                    <p class="text-sm text-gray-500 dark:text-gray-400">No check has run yet. Use “Run checks now”.</p>
                @endif
            </x-filament::section>
        @endforeach
    </div>

    <div class="grid gap-6 xl:grid-cols-2">
        <x-filament::section heading="Outgoing API calls" description="Last 24 hours">
            @if ($calls->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">No outgoing calls in the last 24 hours.</p>
            @else
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Integration</th>
                            <th class="py-2 pe-3 text-end font-medium">Calls</th>
                            <th class="py-2 pe-3 text-end font-medium">Failed</th>
                            <th class="py-2 pe-3 text-end font-medium">Average</th>
                            <th class="py-2 font-medium">Last success</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($calls as $row)
                            <tr>
                                <td class="py-2 pe-3">{{ $row['integration'] }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['total']) }}</td>
                                <td @class(['py-2 pe-3 text-end tabular-nums', 'text-danger-600 dark:text-danger-400 font-semibold' => $row['failed'] > 0])>{{ number_format($row['failed']) }}</td>
                                <td class="py-2 pe-3 text-end tabular-nums">{{ number_format($row['average_ms']) }} ms</td>
                                <td class="py-2">{{ $row['last_success'] ? \Illuminate\Support\Carbon::parse($row['last_success'])->diffForHumans() : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </x-filament::section>

        <x-filament::section heading="Backlog and queues">
            <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm">
                @foreach ($backlog as $label => $count)
                    <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd @class(['text-end tabular-nums', 'text-danger-600 dark:text-danger-400 font-semibold' => $count > 0 && ! str_starts_with($label, 'Deliveries waiting')])>{{ number_format($count) }}</dd>
                @endforeach
                @if ($showsPlatformQueues)
                    <dt class="text-gray-500 dark:text-gray-400">Failed jobs, all organizations (24 h / all)</dt>
                    <dd @class(['text-end tabular-nums', 'text-danger-600 dark:text-danger-400 font-semibold' => $failedJobs > 0])>{{ number_format($failedJobsToday) }} / {{ number_format($failedJobs) }}</dd>
                @endif
            </dl>

            @if ($showsPlatformQueues)
                <h3 class="mt-4 mb-2 text-xs font-medium text-gray-500 dark:text-gray-400">Jobs per queue</h3>
                @if ($queueSizes === null)
                    <p class="text-sm text-danger-600 dark:text-danger-400">The queue backend cannot be reached.</p>
                @else
                    <div class="flex flex-wrap gap-2">
                        @foreach ($queueSizes as $queue => $size)
                            <x-filament::badge :color="$size > 0 ? 'warning' : 'gray'">{{ $queue }}: {{ number_format($size) }}</x-filament::badge>
                        @endforeach
                    </div>
                @endif
            @endif
        </x-filament::section>
    </div>

    <div class="grid gap-6 xl:grid-cols-2">
        <x-filament::section heading="Settings" description="From the server environment. Secrets are never shown.">
            <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm">
                @foreach ($settings as $setting)
                    <dt class="text-gray-500 dark:text-gray-400">{{ $setting['label'] }}</dt>
                    <dd>{{ $setting['value'] }}</dd>
                @endforeach
            </dl>
        </x-filament::section>

        <x-filament::section heading="Meta tokens">
            @forelse ($metaConnections as $connection)
                <div class="flex items-center justify-between gap-3 py-1 text-sm">
                    <span>{{ $connection->name }}</span>
                    <span class="flex items-center gap-2">
                        <span class="text-xs text-gray-500 dark:text-gray-400">
                            {{ $connection->token_expires_at ? 'Expires '.$connection->token_expires_at->diffForHumans() : 'No expiry' }}
                        </span>
                        <x-filament::badge :color="$connection->status->getColor()">{{ $connection->status->getLabel() }}</x-filament::badge>
                    </span>
                </div>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">No Meta connection yet.</p>
            @endforelse
        </x-filament::section>
    </div>

    <x-filament::section heading="Recent API errors" collapsible>
        @if ($recentErrors->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No failed outgoing calls recorded.</p>
        @else
            <table class="w-full text-left text-sm">
                <thead class="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 pe-3 font-medium">When</th>
                        <th class="py-2 pe-3 font-medium">Integration</th>
                        <th class="py-2 pe-3 font-medium">Operation</th>
                        <th class="py-2 pe-3 font-medium">HTTP</th>
                        <th class="py-2 font-medium">Error</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($recentErrors as $call)
                        <tr>
                            <td class="py-2 pe-3 whitespace-nowrap">{{ $call->created_at?->diffForHumans() }}</td>
                            <td class="py-2 pe-3">{{ $call->integration?->getLabel() }}</td>
                            <td class="py-2 pe-3">{{ $call->operation }}</td>
                            <td class="py-2 pe-3 tabular-nums">{{ $call->status_code ?? '—' }}</td>
                            <td class="py-2 break-all">{{ \Illuminate\Support\Str::limit((string) $call->error, 160) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
