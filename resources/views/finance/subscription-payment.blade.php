<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Your payment for {{ config('app.name') }}</title>
</head>
<body style="margin:0;padding:24px 12px;background:#f4f4f5;font-family:Helvetica,Arial,sans-serif;color:#18181b;">
    @php($until = $payment->period_end?->setTimezone($payment->organization->timezone)->format('d M Y'))
    <main style="max-width:640px;margin:0 auto;">
        <h1 style="font-size:22px;margin:0 0 16px;">Your payment for {{ config('app.name') }}</h1>
        <div role="status" style="background:#ffffff;border-radius:8px;padding:16px 20px;line-height:1.6;">
            @switch($payment->status)
                @case(\App\Enums\SubscriptionPaymentStatus::Paid)
                    <p>Thank you. Your payment has arrived, and the {{ $payment->plan->getLabel() }} plan is paid until {{ $until }}. The owners of your organization are told by email.</p>
                    @break
                @case(\App\Enums\SubscriptionPaymentStatus::Attention)
                    <p>Thank you. Your payment has arrived. Our team has to complete the change to your subscription by hand and has been told; you do not need to pay again.</p>
                    @break
                @case(\App\Enums\SubscriptionPaymentStatus::Handled)
                    <p>Your payment has arrived and our team has settled it.</p>
                    @break
                @case(\App\Enums\SubscriptionPaymentStatus::Closed)
                    <p>This payment page is closed and nothing was paid on it. Open the payment link again to choose a plan.</p>
                    @break
                @default
                    <p>Your payment has not been confirmed yet. If you have paid, this can take a few minutes; your subscription changes by itself.</p>
                    <p><a href="{{ route('subscription.payment', ['reference' => $payment->reference]) }}">Check again</a> or <a href="{{ $payment->checkout_url }}" rel="noreferrer">go to the payment page</a>.</p>
            @endswitch
            <p style="font-size:13px;color:#52525b;">Reference: {{ $payment->reference }}</p>
            <p><a href="{{ route('home') }}">Open {{ config('app.name') }}</a></p>
        </div>
    </main>
</body>
</html>
