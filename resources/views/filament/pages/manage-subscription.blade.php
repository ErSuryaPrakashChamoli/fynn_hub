<x-filament-panels::page>
    @php
        $limit = fn (?int $value): string => $value === null ? 'Unlimited' : number_format($value);
        $cell = 'text-end tabular-nums whitespace-nowrap';
    @endphp

    <x-filament::section :heading="$plan->getLabel().' plan'" :description="$status->getDescription()">
        <x-slot name="afterHeader">
            <x-filament::badge :color="$status->getColor()">{{ $status->getLabel() }}</x-filament::badge>
        </x-slot>

        @if ($isManaged)
            <p class="text-sm text-gray-500 dark:text-gray-400">The platform manages this subscription. It has no end date.</p>
        @endif

        <dl class="flex flex-wrap gap-x-8 gap-y-2 text-sm">
            @foreach ($facts as $label => $value)
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="font-medium">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </x-filament::section>

    <x-filament::section heading="Usage">
        <div class="overflow-x-auto">
            <table class="fh-table">
                <thead>
                    <tr>
                        <th>What</th>
                        <th class="text-end">Used</th>
                        <th class="text-end">Plan allows</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($usage as $label => [$used, $allowed])
                        <tr>
                            <td>{{ $label }}</td>
                            <td class="{{ $cell }} {{ $allowed !== null && $used > $allowed ? 'text-danger-600' : '' }}">{{ number_format($used) }}</td>
                            <td class="{{ $cell }}">{{ $limit($allowed) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>

    @if ($payments !== [])
        <x-filament::section heading="Payments">
            <div class="overflow-x-auto">
                <table class="fh-table">
                    <thead>
                        <tr>
                            <th>Paid</th>
                            <th>Plan</th>
                            <th>Period</th>
                            <th class="text-end">Amount</th>
                            <th>Invoice</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($payments as $payment)
                            <tr>
                                <td class="whitespace-nowrap">{{ $payment['paid'] }}</td>
                                <td>{{ $payment['what'] }}</td>
                                <td class="whitespace-nowrap">{{ $payment['period'] ?? ($payment['status'] === \App\Enums\SubscriptionPaymentStatus::Attention ? 'Our team is completing this change' : '—') }}</td>
                                <td class="{{ $cell }}">{{ $payment['amount'] }}</td>
                                <td>
                                    @if ($payment['invoice_url'])
                                        <x-filament::link :href="$payment['invoice_url']" target="_blank">{{ $payment['invoice'] }}</x-filament::link>
                                    @else
                                        <span class="text-gray-500 dark:text-gray-400">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section heading="Plans" collapsible>
        <div class="overflow-x-auto">
            <table class="fh-table">
                <thead>
                    <tr>
                        <th><span class="sr-only">Included</span></th>
                        @foreach ($plans as $option)
                            <th class="text-center">{{ $option->getLabel() }}{{ $option === $plan ? ' (yours)' : '' }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach (['seats' => 'Members', 'workspaces' => 'Workspaces', 'leads_per_month' => 'Leads a month', 'ai_drafts_per_month' => 'AI drafts a month'] as $key => $label)
                        <tr>
                            <td>{{ $label }}</td>
                            @foreach ($plans as $option)
                                <td class="text-center tabular-nums">{{ $limit($option->limit($key)) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    @foreach ($features as $feature)
                        <tr>
                            <td>{{ $feature->getLabel() }}</td>
                            @foreach ($plans as $option)
                                <td class="text-center">{{ $option->includes($feature) ? 'Yes' : '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
