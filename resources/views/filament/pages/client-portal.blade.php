<x-filament-panels::page>
    @php($workspaces = $this->workspaces())

    @if ($workspaces->isEmpty())
        <x-filament::section>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Your account is not linked to a client yet. Ask your agency to give you access.
            </p>
        </x-filament::section>
    @endif

    @foreach ($workspaces as $workspace)
        @php($progress = $this->onboarding($workspace))
        @php($delivery = $this->delivery($workspace))

        <x-filament::section :heading="$workspace->name" :description="$workspace->legal_name">
            <dl class="grid gap-4 text-sm sm:grid-cols-3">
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">Account manager</dt>
                    <dd class="font-medium">{{ $workspace->accountManager?->name ?? 'Being assigned' }}</dd>
                    @if ($workspace->accountManager?->email)
                        <dd><a class="text-primary-600 hover:underline dark:text-primary-400" href="mailto:{{ $workspace->accountManager->email }}">{{ $workspace->accountManager->email }}</a></dd>
                    @endif
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">Client since</dt>
                    <dd class="font-medium">{{ $workspace->client_since?->format('d M Y') ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">Onboarding</dt>
                    <dd class="font-medium">
                        @if ($workspace->onboarding_completed_at)
                            Complete
                        @elseif ($progress['total'] > 0)
                            {{ $progress['done'] }} of {{ $progress['total'] }} steps done
                        @else
                            —
                        @endif
                    </dd>
                </div>
            </dl>

            @if ($delivery !== null && ($delivery['committed'] > 0 || $delivery['planned'] > 0))
                <h3 class="mt-6 text-sm font-semibold">This month's work</h3>
                <dl class="mt-2 grid gap-4 text-sm sm:grid-cols-4">
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Agreed</dt>
                        <dd class="font-medium tabular-nums">{{ $delivery['committed'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">In progress</dt>
                        <dd class="font-medium tabular-nums">{{ $delivery['in_progress'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Awaiting your approval</dt>
                        <dd class="font-medium tabular-nums">
                            @if ($delivery['awaiting_approval'] > 0)
                                <a class="text-primary-600 hover:underline dark:text-primary-400" href="{{ $this->approvalsUrl($workspace) }}">{{ $delivery['awaiting_approval'] }}, review now</a>
                            @else
                                0
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Delivered</dt>
                        <dd class="font-medium tabular-nums">{{ $delivery['delivered'] }}</dd>
                    </div>
                </dl>
            @endif

            @if ($workspace->brands->isNotEmpty())
                <h3 class="mt-6 text-sm font-semibold">Brands</h3>
                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                    @foreach ($workspace->brands as $brand)
                        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                            <p class="font-medium">{{ $brand->name }}</p>
                            @if ($brand->tagline)
                                <p class="text-gray-500 dark:text-gray-400">{{ $brand->tagline }}</p>
                            @endif
                            @if ($brand->colors)
                                <div class="mt-2 flex flex-wrap gap-2">
                                    @foreach ($brand->colors as $color)
                                        <span class="inline-flex items-center gap-1 text-xs">
                                            <span class="inline-block h-4 w-4 rounded border border-gray-300 dark:border-white/20" style="background-color: {{ preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($color['hex'] ?? '')) ? $color['hex'] : 'transparent' }}"></span>
                                            {{ $color['name'] ?? '' }}
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                            @if ($brand->fonts)
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Fonts: {{ implode(', ', $brand->fonts) }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($workspace->accounts->isNotEmpty())
                <h3 class="mt-6 text-sm font-semibold">Accounts we manage or track</h3>
                <ul class="mt-2 divide-y divide-gray-200 text-sm dark:divide-white/10">
                    @foreach ($workspace->accounts as $account)
                        <li class="flex items-center justify-between gap-3 py-2">
                            <span>
                                <span class="text-gray-500 dark:text-gray-400">{{ $account->platform->getLabel() }}:</span>
                                {{ $account->name }}
                            </span>
                            <x-filament::badge :color="$account->access_status->getColor()">{{ $account->access_status->getLabel() }}</x-filament::badge>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endforeach

    @php($contentAwaiting = $this->contentAwaitingApproval())

    @if ($contentAwaiting !== null)
        <x-filament::section heading="Content for your approval" :description="$contentAwaiting === 0 ? 'Nothing waiting for you' : $contentAwaiting.' waiting for your decision'">
            <x-filament::button tag="a" :href="$this->contentUrl()" :color="$contentAwaiting > 0 ? 'primary' : 'gray'" icon="heroicon-o-pencil-square">Review content</x-filament::button>
        </x-filament::section>
    @endif

    <x-filament::section heading="Requests" :description="$this->openRequests().' open'">
        <div class="flex flex-wrap gap-3">
            <x-filament::button tag="a" :href="$this->newRequestUrl()" icon="heroicon-o-plus">New request</x-filament::button>
            <x-filament::button tag="a" :href="$this->requestsUrl()" color="gray">See all requests</x-filament::button>
        </div>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
