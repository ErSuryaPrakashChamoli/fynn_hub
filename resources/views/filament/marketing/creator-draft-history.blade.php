@php
    $timezone = \App\Support\Tenancy\TenantContext::timezone();
@endphp
<div class="overflow-x-auto">
    <table class="fh-table">
        <thead>
            <tr>
                <th>Draft</th>
                <th>Sent</th>
                <th>Malware scan</th>
                <th>Review</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($drafts as $draft)
                <tr>
                    <td>
                        <div class="font-medium">{{ $draft->version }} · {{ $draft->file_name }}</div>
                        @if (filled($draft->note))
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $draft->note }}</div>
                        @endif
                    </td>
                    <td class="whitespace-nowrap">{{ $draft->created_at->setTimezone($timezone)->format('d M Y, H:i') }}</td>
                    <td>{{ $draft->scanStatus()->getLabel() }}</td>
                    <td>
                        <div>{{ $draft->review_status?->getLabel() ?? '—' }}</div>
                        @if ($draft->reviewed_at !== null)
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $draft->reviewedBy?->name }} · {{ $draft->reviewed_at->setTimezone($timezone)->format('d M Y, H:i') }}</div>
                        @endif
                        @if (filled($draft->review_note))
                            <div class="text-xs">{{ $draft->review_note }}</div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
