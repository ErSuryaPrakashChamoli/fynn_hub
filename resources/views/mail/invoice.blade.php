<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $document['title'] }} {{ $document['number'] }}</title></head>
<body style="margin:0;padding:16px;background:#f3f4f6;">
    <x-finance.invoice-document :document="$document" />
    @if ($url)
        <p style="font-family:Helvetica,Arial,sans-serif;font-size:14px;text-align:center;margin-top:16px;">
            <a href="{{ $url }}" style="color:#2563eb;">View this invoice in your account</a>
        </p>
    @endif
</body>
</html>
