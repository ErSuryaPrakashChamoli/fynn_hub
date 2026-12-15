@props(['document'])
@php
    $cell = 'padding:6px 8px;border-bottom:1px solid #e5e7eb;vertical-align:top;';
    $num = $cell.'text-align:right;white-space:nowrap;';
    $muted = 'color:#6b7280;font-size:12px;';
@endphp
<div style="font-family:Helvetica,Arial,sans-serif;font-size:14px;color:#111827;background:#ffffff;max-width:800px;margin:0 auto;padding:24px;">
    <table style="width:100%;border-collapse:collapse;">
        <tr>
            <td style="vertical-align:top;">
                <div style="{{ $muted }}">Proposal</div>
                <div style="font-size:22px;font-weight:bold;">{{ $document['title'] }}</div>
                <div style="margin-top:4px;">For {{ $document['client'] }}</div>
            </td>
            <td style="vertical-align:top;text-align:right;font-size:13px;">
                <div>Date: {{ $document['date'] }}</div>
                <div>Valid until: {{ $document['valid_until'] }}</div>
                @if ($document['starts_on'])<div>Proposed start: {{ $document['starts_on'] }}</div>@endif
            </td>
        </tr>
    </table>

    <div style="margin-top:16px;">
        <div style="{{ $muted }}">From</div>
        <div>{{ $document['from']['name'] }}</div>
        @if (filled($document['from']['address']))<div style="{{ $muted }}">{!! nl2br(e($document['from']['address'])) !!}</div>@endif
    </div>

    @if (filled($document['introduction']))
        <div style="margin-top:20px;line-height:1.6;">{!! nl2br(e($document['introduction'])) !!}</div>
    @endif

    @foreach ([['Every month', $document['monthly'], $document['monthly_total'], 'Total per month'], ['One-time', $document['one_time'], $document['one_time_total'], 'Total one-time']] as [$heading, $lines, $total, $totalLabel])
        @if ($lines !== [])
            <div style="margin-top:20px;font-weight:bold;">{{ $heading }}</div>
            <table style="width:100%;border-collapse:collapse;margin-top:6px;">
                <thead>
                    <tr style="{{ $muted }}">
                        <th style="{{ $cell }}text-align:left;">Description</th>
                        <th style="{{ $num }}">Qty</th>
                        <th style="{{ $num }}">Rate</th>
                        <th style="{{ $num }}">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr>
                            <td style="{{ $cell }}">{{ $line['description'] }}</td>
                            <td style="{{ $num }}">{{ $line['quantity'] }}</td>
                            <td style="{{ $num }}">{{ $line['unit_price'] }}</td>
                            <td style="{{ $num }}">{{ $line['amount'] }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td colspan="3" style="text-align:right;padding:6px 8px;font-weight:bold;">{{ $totalLabel }}</td>
                        <td style="text-align:right;padding:6px 8px;font-weight:bold;white-space:nowrap;">{{ $total }}</td>
                    </tr>
                </tbody>
            </table>
        @endif
    @endforeach

    @if ($document['tax_note'])
        <div style="margin-top:12px;{{ $muted }}">{{ $document['tax_note'] }}</div>
    @endif

    @if (filled($document['terms']))
        <div style="margin-top:20px;">
            <div style="{{ $muted }}">Terms</div>
            <div style="line-height:1.6;">{!! nl2br(e($document['terms'])) !!}</div>
        </div>
    @endif
</div>
