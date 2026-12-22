<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $document['title'] }} {{ $document['number'] }}</title>
    <style>@media print { .no-print { display: none; } body { background: #ffffff !important; padding: 0 !important; } }</style>
</head>
<body style="margin:0;padding:24px 12px;background:#f1f5f9;font-family:system-ui,-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">
    <main style="max-width:800px;margin:0 auto;">
        <p class="no-print" style="font-size:13px;color:#475569;">Print this page, or save it as a PDF from the print dialog.</p>
        <x-finance.invoice-document :document="$document" />
    </main>
</body>
</html>
