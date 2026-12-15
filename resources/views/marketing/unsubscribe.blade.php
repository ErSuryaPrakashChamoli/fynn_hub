<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Unsubscribe</title>
</head>
<body style="margin:0;padding:48px 16px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">
    <main style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:8px;padding:32px;">
        @if ($done)
            <h1 style="font-size:20px;margin:0 0 12px;">You are unsubscribed</h1>
            <p style="margin:0;line-height:1.6;">{{ $organization ?? 'We' }} will not send you marketing messages by {{ $channel }} any more. Messages about an enquiry you made may still reach you.</p>
        @else
            <h1 style="font-size:20px;margin:0 0 12px;">Unsubscribe</h1>
            <p style="margin:0 0 24px;line-height:1.6;">Stop marketing messages by {{ $channel }} from {{ $organization ?? 'this sender' }}?</p>
            <form method="post" action="{{ request()->fullUrl() }}">
                <button type="submit" style="background:#18181b;color:#ffffff;border:0;border-radius:6px;padding:12px 20px;font-size:15px;cursor:pointer;">Unsubscribe</button>
            </form>
        @endif
    </main>
</body>
</html>
