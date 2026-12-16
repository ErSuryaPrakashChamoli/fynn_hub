@php
    $document = app(\App\Services\Finance\CreditNoteDocument::class)->data($getRecord());
@endphp
<x-report-print-styles />
<style>
    @media print {
        .fi-header { display: none !important; }
        .fi-invoice-sheet { box-shadow: none !important; border: 0 !important; }
    }
</style>
<div class="fi-invoice-sheet overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
    <x-finance.invoice-document :document="$document" />
</div>
