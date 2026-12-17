@php
    $timezone = \App\Support\Tenancy\TenantContext::timezone();
@endphp
<div class="overflow-x-auto">
    <table class="w-full text-left text-sm">
        <thead class="text-xs text-gray-500 dark:text-gray-400">
            <tr>
                <th class="py-2 pe-3 font-medium">Draft</th>
                <th class="py-2 pe-3 font-medium">Sent</th>
                <th class="py-2 pe-3 font-medium">Malware scan</th>
                <th class="py-2 pe-3 font-medium">Review</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($drafts as $draft)
                <tr>
                    <td class="py-2 pe-3">
                        <div class="font-medium">{{ $draft->version }} · {{ $draft->file_name }}</div>
                        @if (filled($draft->note))
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $draft->note }}</div>
                        @endif
                    </td>
                    <td class="py-2 pe-3 whitespace-nowrap">{{ $draft->created_at->setTimezone($timezone)->format('d M Y, H:i') }}</td>
                    <td class="py-2 pe-3">{{ $draft->scanStatus()->getLabel() }}</td>
                    <td class="py-2 pe-3">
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
