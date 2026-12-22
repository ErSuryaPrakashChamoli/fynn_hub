<aside class="fh-auth-panel">
    @include('filament.brand')

    <div>
        <p class="fh-auth-panel-title">Every lead, client and campaign in one place.</p>
        <ul class="fh-auth-panel-list">
            @foreach ([
                'Leads from your website, Meta and Google, sent to the right person',
                'Client work, content and approvals, on time',
                'Invoices, profitability and reports from the same figures',
            ] as $point)
                <li>
                    <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::CheckCircle" class="fh-auth-panel-icon" />
                    <span>{{ $point }}</span>
                </li>
            @endforeach
        </ul>
    </div>

    <p class="fh-auth-panel-foot">&copy; {{ now()->year }} {{ config('app.name') }}</p>
</aside>
