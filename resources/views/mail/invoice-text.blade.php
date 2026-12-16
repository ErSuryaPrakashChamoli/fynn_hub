{{ $document['title'] }} {{ $document['number'] }}
From: {{ $document['seller']['name'] ?? '' }}
To: {{ $document['buyer']['name'] ?? '' }}
@if ($document['issue_date'])Issued: {{ $document['issue_date'] }}
@endif
@if ($document['due_date'])Due: {{ $document['due_date'] }}
@endif

@foreach ($document['lines'] as $line)
- {{ $line['description'] }}: {{ $line['quantity'] }} x {{ $line['unit_price'] }} = {{ $line['amount'] }}
@endforeach

Subtotal: {{ $document['subtotal'] }}
@foreach ($document['breakdown'] as $row)
{{ $row['label'] }}: {{ $row['amount'] }}
@endforeach
Total: {{ $document['total'] }}
@if ($document['credited'] ?? null)Credited: {{ $document['credited'] }}
@endif
@if ($document['balance']){{ $document['balance_label'] ?? 'Balance due' }}: {{ $document['balance'] }}
@endif
@if (filled($document['seller']['payment_instructions'] ?? null))

How to pay:
{{ $document['seller']['payment_instructions'] }}
@endif
@if ($url)

View this invoice in your account: {{ $url }}
@endif
