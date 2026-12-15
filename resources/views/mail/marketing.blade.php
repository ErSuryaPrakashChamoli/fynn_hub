<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $subjectLine }}</title>
</head>
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:8px;">
        <tr>
            <td style="padding:32px;font-size:15px;line-height:1.6;">
                @foreach (preg_split('/\R{2,}/', trim($body)) as $paragraph)
                    <p style="margin:0 0 16px;">{!! nl2br(e($paragraph)) !!}</p>
                @endforeach
            </td>
        </tr>
        @if ($unsubscribeUrl)
            <tr>
                <td style="padding:16px 32px 32px;font-size:12px;color:#71717a;border-top:1px solid #e4e4e7;">
                    You are receiving this because you agreed to hear from {{ $senderName }}.
                    <a href="{{ $unsubscribeUrl }}" style="color:#71717a;">Unsubscribe</a>
                </td>
            </tr>
        @endif
    </table>
</body>
</html>
