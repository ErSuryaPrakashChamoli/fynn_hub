@php
    $proposal = $getRecord();
    $document = app(\App\Services\Clients\ProposalDocument::class)->data($proposal);
    $timezone = \App\Support\Tenancy\TenantContext::timezone();
    $setUp = $proposal->lines()->whereNotNull('service_agreement_id')->count();
@endphp
<x-report-print-styles />
<style>
    @media print {
        .fi-header, .fi-proposal-meta { display: none !important; }
        .fi-proposal-sheet { box-shadow: none !important; border: 0 !important; }
    }
</style>
<div class="space-y-3">
    <div class="fi-proposal-meta flex flex-wrap gap-x-6 gap-y-1 text-sm text-gray-500 dark:text-gray-400">
        <span>Status: <x-filament::badge :color="$proposal->isExpired() ? 'warning' : $proposal->status->getColor()" class="inline-flex">{{ $proposal->isExpired() ? 'Expired' : $proposal->status->getLabel() }}</x-filament::badge></span>
        @if ($proposal->sent_at)
            <span>Sent {{ $proposal->sent_at->toImmutable()->setTimezone($timezone)->format('d M Y, H:i') }} to {{ $proposal->sent_to }}</span>
        @endif
        @if ($proposal->status === \App\Enums\ProposalStatus::Accepted)
            <span>Accepted by {{ $proposal->accepted_by_name }} on {{ $proposal->responded_at?->toImmutable()->setTimezone($timezone)->format('d M Y') }} {{ $proposal->recorded_by_user_id ? '(recorded by staff)' : '(through the client\'s link)' }}</span>
        @endif
        @if ($proposal->status === \App\Enums\ProposalStatus::Declined)
            <span>Declined on {{ $proposal->responded_at?->toImmutable()->setTimezone($timezone)->format('d M Y') }}@if (filled($proposal->response_note)): "{{ $proposal->response_note }}"@endif</span>
        @endif
        @if ($setUp > 0)
            <span>{{ $setUp }} service agreement(s) drafted from this proposal</span>
        @endif
        @if ($proposal->status === \App\Enums\ProposalStatus::Draft)
            <span>Draft: not yet sent.</span>
        @endif
    </div>
    <div class="fi-proposal-sheet overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
        <x-finance.proposal-document :document="$document" />
    </div>
</div>
