<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Unsubscribe</title>
</head>
<body style="margin:0;padding:48px 16px;background:#f1f5f9;font-family:system-ui,-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">
    <main style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:12px;box-shadow:0 0 0 1px #e2e8f0,0 1px 2px rgba(15,23,42,.05);padding:32px;">
        @if ($done)
            <h1 style="font-size:20px;margin:0 0 12px;">You are unsubscribed</h1>
            <p style="margin:0;line-height:1.6;">{{ $organization ?? 'We' }} will not send you marketing messages by {{ $channel }} any more. Messages about an enquiry you made may still reach you.</p>
        @else
            <h1 style="font-size:20px;margin:0 0 12px;">Unsubscribe</h1>
            <p style="margin:0 0 24px;line-height:1.6;">Stop marketing messages by {{ $channel }} from {{ $organization ?? 'this sender' }}?</p>
            <form method="post" action="{{ request()->fullUrl() }}">
                <button type="submit" style="background:#14688f;color:#ffffff;font-weight:600;border:0;border-radius:8px;padding:12px 20px;font-size:15px;cursor:pointer;">Unsubscribe</button>
            </form>
        @endif
    </main>
</body>
</html>
