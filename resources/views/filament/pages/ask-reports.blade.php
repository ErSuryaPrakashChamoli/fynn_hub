<x-filament-panels::page>
    {{ $this->form }}

    @if ($report !== null)
        <x-filament::section heading="How your question was read" description="The AI chose these settings. Check that they are what you asked for; if not, ask it another way.">
            <p class="mb-4 text-sm">“{{ $asked }}”</p>
            <dl class="grid gap-4 text-sm sm:grid-cols-2 xl:grid-cols-4">
                @foreach ($reading as $label => $text)
                    <div>
                        <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                        <dd class="font-medium">{{ $text }}</dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>

        <x-filament::section heading="Answer" description="Worked out by {{ config('app.name') }} from the leads you can see, not by the AI.">
            <x-custom-report-table :report="$report" :result="$result" :display="$display" />
            <div class="mt-4">{{ $this->saveReportAction }}</div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
