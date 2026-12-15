{{-- Plain text: not HTML, so nothing is escaped. --}}
{!! $body !!}
@if ($unsubscribeUrl)

--
You are receiving this because you agreed to hear from {!! $senderName !!}.
Unsubscribe: {!! $unsubscribeUrl !!}
@endif
