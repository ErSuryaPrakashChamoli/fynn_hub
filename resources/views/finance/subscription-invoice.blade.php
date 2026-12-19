<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $document['title'] }} {{ $document['number'] }}</title>
    <style>@media print { .no-print { display: none; } body { background: #ffffff !important; padding: 0 !important; } }</style>
</head>
<body style="margin:0;padding:24px 12px;background:#f4f4f5;font-family:Helvetica,Arial,sans-serif;color:#18181b;">
    <main style="max-width:800px;margin:0 auto;">
        <p class="no-print" style="font-size:13px;color:#52525b;">Print this page, or save it as a PDF from the print dialog.</p>
        <x-finance.invoice-document :document="$document" />
    </main>
</body>
</html>
