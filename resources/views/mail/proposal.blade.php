<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Proposal: {{ $document['title'] }}</title></head>
<body style="margin:0;padding:16px;background:#f3f4f6;">
    <p style="font-family:Helvetica,Arial,sans-serif;font-size:14px;text-align:center;margin:0 0 16px;">
        <a href="{{ $url }}" style="display:inline-block;background:#111827;color:#ffffff;text-decoration:none;border-radius:6px;padding:10px 18px;">View and answer the proposal</a>
    </p>
    <x-finance.proposal-document :document="$document" />
</body>
</html>
