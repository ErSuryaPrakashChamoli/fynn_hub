<x-filament-panels::page>
    @php
        $limit = fn (?int $value): string => $value === null ? 'Unlimited' : number_format($value);
        $cell = 'py-2 pe-3 text-end tabular-nums whitespace-nowrap';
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
            <table class="w-full text-left text-sm">
                <thead class="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 pe-3 font-medium">What</th>
                        <th class="py-2 pe-3 text-end font-medium">Used</th>
                        <th class="py-2 pe-3 text-end font-medium">Plan allows</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($usage as $label => [$used, $allowed])
                        <tr>
                            <td class="py-2 pe-3">{{ $label }}</td>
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
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-2 pe-3 font-medium">Paid</th>
                            <th class="py-2 pe-3 font-medium">Plan</th>
                            <th class="py-2 pe-3 font-medium">Period</th>
                            <th class="py-2 pe-3 text-end font-medium">Amount</th>
                            <th class="py-2 pe-3 font-medium">Invoice</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($payments as $payment)
                            <tr>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $payment['paid'] }}</td>
                                <td class="py-2 pe-3">{{ $payment['what'] }}</td>
                                <td class="py-2 pe-3 whitespace-nowrap">{{ $payment['period'] ?? ($payment['status'] === \App\Enums\SubscriptionPaymentStatus::Attention ? 'Our team is completing this change' : '—') }}</td>
                                <td class="{{ $cell }}">{{ $payment['amount'] }}</td>
                                <td class="py-2 pe-3">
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
            <table class="w-full text-left text-sm">
                <thead class="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 pe-3 font-medium"><span class="sr-only">Included</span></th>
                        @foreach ($plans as $option)
                            <th class="py-2 pe-3 text-center font-medium">{{ $option->getLabel() }}{{ $option === $plan ? ' (yours)' : '' }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach (['seats' => 'Members', 'workspaces' => 'Workspaces', 'leads_per_month' => 'Leads a month', 'ai_drafts_per_month' => 'AI drafts a month'] as $key => $label)
                        <tr>
                            <td class="py-2 pe-3">{{ $label }}</td>
                            @foreach ($plans as $option)
                                <td class="py-2 pe-3 text-center tabular-nums">{{ $limit($option->limit($key)) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    @foreach ($features as $feature)
                        <tr>
                            <td class="py-2 pe-3">{{ $feature->getLabel() }}</td>
                            @foreach ($plans as $option)
                                <td class="py-2 pe-3 text-center">{{ $option->includes($feature) ? 'Yes' : '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
