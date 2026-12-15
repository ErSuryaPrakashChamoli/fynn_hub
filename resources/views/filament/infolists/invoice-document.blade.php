@php
    $invoice = $getRecord();
    $document = app(\App\Services\Finance\InvoiceDocument::class)->data($invoice);
@endphp
<x-report-print-styles />
<style>
    @media print {
        .fi-header, .fi-resource-relation-managers, .fi-invoice-meta { display: none !important; }
        .fi-invoice-sheet { box-shadow: none !important; border: 0 !important; }
    }
</style>
<div class="space-y-3">
    <div class="fi-invoice-meta flex flex-wrap gap-x-6 gap-y-1 text-sm text-gray-500 dark:text-gray-400">
        <span>Status: <x-filament::badge :color="$invoice->isOverdue() ? 'danger' : $invoice->status->getColor()" class="inline-flex">{{ $invoice->isOverdue() ? 'Overdue' : $invoice->status->getLabel() }}</x-filament::badge></span>
        @if ($invoice->sent_at)
            <span>Sent {{ $invoice->sent_at->toImmutable()->setTimezone(\App\Support\Tenancy\TenantContext::timezone())->format('d M Y, H:i') }}</span>
        @endif
        @if ($invoice->status === \App\Enums\InvoiceStatus::Void)
            <span>Voided {{ $invoice->voided_at?->toImmutable()->setTimezone(\App\Support\Tenancy\TenantContext::timezone())->format('d M Y') }}: {{ $invoice->void_reason }}</span>
        @endif
        @if ($invoice->status === \App\Enums\InvoiceStatus::Draft)
            <span>Draft: amounts follow your current billing settings until the invoice is issued.</span>
        @endif
    </div>
    <div class="fi-invoice-sheet overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
        <x-finance.invoice-document :document="$document" />
    </div>
</div>
