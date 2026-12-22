<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Pay for {{ config('app.name') }}</title>
</head>
<body style="margin:0;padding:24px 12px;background:#f1f5f9;font-family:system-ui,-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">
    @php
        $box = 'background:#ffffff;border-radius:12px;box-shadow:0 0 0 1px #e2e8f0,0 1px 2px rgba(15,23,42,.05);padding:20px 24px;margin-bottom:16px;line-height:1.6;';
        $label = 'display:block;font-size:13px;margin:12px 0 4px;';
        $input = 'width:100%;box-sizing:border-box;padding:8px;border:1px solid #94a3b8;border-radius:8px;font-size:15px;font-family:inherit;background:#ffffff;';
        $money = fn (int $minor, string $currency): string => \Illuminate\Support\Number::currency($minor / 100, $currency, 'en_IN');
        $day = fn (\DateTimeInterface $moment): string => \Carbon\CarbonImmutable::instance($moment)->setTimezone($customer->timezone)->format('d M Y');
        $available = collect($offers)->filter(fn ($offer) => $offer->problems === []);
    @endphp
    <main style="max-width:640px;margin:0 auto;">
        <h1 style="font-size:22px;margin:0 0 4px;">Pay for {{ config('app.name') }}</h1>
        <p style="margin:0 0 16px;color:#475569;">{{ $customer->name }}</p>

        @if ($errors->any())
            <div role="alert" style="{{ $box }}border:1px solid #dc2626;color:#991b1b;">
                @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            </div>
        @endif

        @if ($refusal !== null || $offers === [])
            <div style="{{ $box }}">{{ $refusal ?? 'There is nothing to pay for now. Your next period can be paid for once the current one has begun.' }}</div>
        @else
            <form method="post" action="{{ request()->fullUrl() }}">
                @csrf
                <fieldset style="{{ $box }}border:0;margin-left:0;margin-right:0;">
                    <legend style="font-size:17px;font-weight:bold;float:left;margin-bottom:8px;">Plan</legend>
                    <div style="clear:both;">
                        @foreach ($offers as $offer)
                            @php($blocked = $offer->problems !== [])
                            <label style="display:flex;gap:10px;align-items:flex-start;padding:10px 0;border-top:1px solid #e2e8f0;{{ $blocked ? 'color:#64748b;' : 'cursor:pointer;' }}">
                                <input type="radio" name="plan" value="{{ $offer->key() }}" required @checked(old('plan', $available->count() === 1 ? $available->first()->key() : null) === $offer->key()) @disabled($blocked) style="margin-top:5px;">
                                <span style="flex:1;">
                                    <strong>{{ $offer->plan->getLabel() }}, {{ mb_strtolower($offer->interval->getLabel()) }}</strong>
                                    <span style="display:block;font-size:13px;color:#475569;">
                                        @if ($blocked)
                                            {{ implode(' ', $offer->problems) }}
                                        @elseif ($offer->purpose === \App\Enums\SubscriptionPaymentPurpose::Renewal)
                                            The next period. It follows the last one without a gap.
                                        @elseif ($offer->purpose === \App\Enums\SubscriptionPaymentPurpose::Upgrade)
                                            Starts as soon as you have paid. {{ $money($offer->credit, $offer->currency) }} is taken off for what is left of your paid period, until {{ $day($offer->replacesUntil) }}.
                                        @else
                                            Starts as soon as you have paid.
                                        @endif
                                    </span>
                                </span>
                                <span style="text-align:right;white-space:nowrap;">
                                    {{ $money($offer->total(), $offer->currency) }}
                                    <span style="display:block;font-size:13px;color:#475569;">{{ $offer->tax > 0 ? 'with '.$money($offer->tax, $offer->currency).' tax' : 'no tax' }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <div style="{{ $box }}">
                    <h2 style="font-size:17px;margin:0;">Invoice to</h2>
                    <label for="name" style="{{ $label }}">Legal name</label>
                    <input id="name" name="name" value="{{ old('name', $buyer['name']) }}" maxlength="200" required autocomplete="organization" style="{{ $input }}">
                    <label for="address" style="{{ $label }}">Address</label>
                    <textarea id="address" name="address" maxlength="1000" rows="3" required autocomplete="street-address" style="{{ $input }}">{{ old('address', $buyer['address']) }}</textarea>
                    @if ($states !== [])
                        <label for="state_code" style="{{ $label }}">State</label>
                        <select id="state_code" name="state_code" required style="{{ $input }}">
                            <option value="">Choose</option>
                            @foreach ($states as $code => $name)
                                <option value="{{ $code }}" @selected((string) old('state_code', $buyer['state_code']) === (string) $code)>{{ $name }}</option>
                            @endforeach
                        </select>
                    @endif
                    <label for="tax_id" style="{{ $label }}">{{ $states !== [] ? 'GSTIN' : 'Tax ID' }} (if you have one)</label>
                    <input id="tax_id" name="tax_id" value="{{ old('tax_id', $buyer['tax_id']) }}" maxlength="30" autocomplete="off" style="{{ $input }}">
                </div>

                <button type="submit" @disabled($available->isEmpty()) style="background:#14688f;color:#ffffff;font-weight:600;border:0;border-radius:8px;padding:12px 20px;font-size:16px;cursor:pointer;">Continue to payment</button>
                <p style="font-size:13px;color:#475569;">You pay on our payment provider's page. {{ config('app.name') }} never sees your card or bank details. Each payment is for one period; nothing is charged by itself later.</p>
            </form>
        @endif
    </main>
</body>
</html>
