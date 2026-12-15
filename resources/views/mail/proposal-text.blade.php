Proposal: {{ $document['title'] }}
From: {{ $document['from']['name'] }}
For: {{ $document['client'] }}
Valid until: {{ $document['valid_until'] }}
@if ($document['monthly'] !== [])

Every month:
@foreach ($document['monthly'] as $line)
- {{ $line['description'] }}: {{ $line['quantity'] }} x {{ $line['unit_price'] }} = {{ $line['amount'] }}
@endforeach
Total per month: {{ $document['monthly_total'] }}
@endif
@if ($document['one_time'] !== [])

One-time:
@foreach ($document['one_time'] as $line)
- {{ $line['description'] }}: {{ $line['quantity'] }} x {{ $line['unit_price'] }} = {{ $line['amount'] }}
@endforeach
Total one-time: {{ $document['one_time_total'] }}
@endif
@if ($document['tax_note'])

{{ $document['tax_note'] }}
@endif

View and answer the proposal: {{ $url }}
