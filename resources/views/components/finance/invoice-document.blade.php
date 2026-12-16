@props(['document'])
@php
    $cell = 'padding:6px 8px;border-bottom:1px solid #e5e7eb;vertical-align:top;';
    $num = $cell.'text-align:right;white-space:nowrap;';
    $muted = 'color:#6b7280;font-size:12px;';
    $party = fn (array $p): string => collect([
        e($p['name'] ?? ''),
        nl2br(e($p['address'] ?? '')),
        filled($p['tax_id'] ?? null) ? 'Tax ID: '.e($p['tax_id']) : null,
        filled($p['state'] ?? null) ? 'State: '.e($p['state']).' ('.e($p['state_code'] ?? '').')' : null,
    ])->filter()->implode('<br>');
@endphp
<div style="font-family:Helvetica,Arial,sans-serif;font-size:14px;color:#111827;background:#ffffff;max-width:800px;margin:0 auto;padding:24px;">
    <table style="width:100%;border-collapse:collapse;">
        <tr>
            <td style="vertical-align:top;">
                <div style="font-size:22px;font-weight:bold;">{{ $document['title'] }}</div>
                <div style="{{ $muted }}">{{ $document['number'] }}@if (($document['status'] ?? null) === \App\Enums\InvoiceStatus::Void) · VOID @endif</div>
            </td>
            <td style="vertical-align:top;text-align:right;font-size:13px;">
                @if ($document['issue_date'])<div>Issued: {{ $document['issue_date'] }}</div>@endif
                @if ($document['due_date'])<div>Due: {{ $document['due_date'] }}</div>@endif
                @if ($document['period'])<div>Period: {{ $document['period'] }}</div>@endif
                @if ($document['place_of_supply'])<div>Place of supply: {{ $document['place_of_supply'] }}</div>@endif
                @foreach ($document['references'] ?? [] as $label => $value)<div>{{ $label }}: {{ $value }}</div>@endforeach
            </td>
        </tr>
    </table>

    <table style="width:100%;border-collapse:collapse;margin-top:20px;">
        <tr>
            <td style="width:50%;vertical-align:top;padding-right:12px;">
                <div style="{{ $muted }}">From</div>
                <div>{!! $party($document['seller']) !!}</div>
            </td>
            <td style="width:50%;vertical-align:top;">
                <div style="{{ $muted }}">{{ $document['buyer_label'] ?? 'Bill to' }}</div>
                <div>{!! $party($document['buyer']) !!}</div>
            </td>
        </tr>
    </table>

    <table style="width:100%;border-collapse:collapse;margin-top:20px;">
        <thead>
            <tr style="{{ $muted }}">
                <th style="{{ $cell }}text-align:left;">Description</th>
                @if ($document['show_sac'])<th style="{{ $cell }}text-align:left;">SAC/HSN</th>@endif
                @if ($document['show_quantity'] ?? true)
                    <th style="{{ $num }}">Qty</th>
                    <th style="{{ $num }}">Rate</th>
                @endif
                @if ($document['show_tax'])<th style="{{ $num }}">Tax</th>@endif
                <th style="{{ $num }}">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($document['lines'] as $line)
                <tr>
                    <td style="{{ $cell }}">{{ $line['description'] }}</td>
                    @if ($document['show_sac'])<td style="{{ $cell }}">{{ $line['sac_code'] }}</td>@endif
                    @if ($document['show_quantity'] ?? true)
                        <td style="{{ $num }}">{{ $line['quantity'] }}</td>
                        <td style="{{ $num }}">{{ $line['unit_price'] }}</td>
                    @endif
                    @if ($document['show_tax'])<td style="{{ $num }}">{{ $line['tax_rate'] }}</td>@endif
                    <td style="{{ $num }}">{{ $line['amount'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table style="width:100%;border-collapse:collapse;margin-top:12px;">
        <tr><td style="text-align:right;padding:3px 8px;">Subtotal</td><td style="text-align:right;padding:3px 8px;width:160px;white-space:nowrap;">{{ $document['subtotal'] }}</td></tr>
        @foreach ($document['breakdown'] as $row)
            <tr><td style="text-align:right;padding:3px 8px;">{{ $row['label'] }}</td><td style="text-align:right;padding:3px 8px;white-space:nowrap;">{{ $row['amount'] }}</td></tr>
        @endforeach
        <tr><td style="text-align:right;padding:6px 8px;font-weight:bold;border-top:1px solid #111827;">Total</td><td style="text-align:right;padding:6px 8px;font-weight:bold;border-top:1px solid #111827;white-space:nowrap;">{{ $document['total'] }}</td></tr>
        @if ($document['paid'])
            <tr><td style="text-align:right;padding:3px 8px;">Paid</td><td style="text-align:right;padding:3px 8px;white-space:nowrap;">{{ $document['paid'] }}</td></tr>
        @endif
        @if ($document['credited'] ?? null)
            <tr><td style="text-align:right;padding:3px 8px;">Credited</td><td style="text-align:right;padding:3px 8px;white-space:nowrap;">{{ $document['credited'] }}</td></tr>
        @endif
        @if ($document['balance'])
            <tr><td style="text-align:right;padding:3px 8px;font-weight:bold;">{{ $document['balance_label'] ?? 'Balance due' }}</td><td style="text-align:right;padding:3px 8px;font-weight:bold;white-space:nowrap;">{{ $document['balance'] }}</td></tr>
        @endif
    </table>

    @if (filled($document['seller']['payment_instructions'] ?? null))
        <div style="margin-top:20px;">
            <div style="{{ $muted }}">How to pay</div>
            <div>{!! nl2br(e($document['seller']['payment_instructions'])) !!}</div>
        </div>
    @endif

    @if (filled($document['notes']))
        <div style="margin-top:16px;">
            <div style="{{ $muted }}">Notes</div>
            <div>{!! nl2br(e($document['notes'])) !!}</div>
        </div>
    @endif
</div>
