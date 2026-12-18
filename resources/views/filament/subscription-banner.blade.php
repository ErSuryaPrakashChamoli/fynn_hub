<div role="status" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-warning-50 px-4 py-3 text-sm text-warning-800 ring-1 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-200">
    <span>{{ $message }}</span>
    <x-filament::link :href="\App\Filament\Pages\ManageSubscription::getUrl()" color="warning">Subscription</x-filament::link>
</div>
