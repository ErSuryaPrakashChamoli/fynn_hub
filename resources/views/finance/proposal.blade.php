<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Proposal: {{ $document['title'] }}</title>
</head>
<body style="margin:0;padding:24px 12px;background:#f4f4f5;font-family:Helvetica,Arial,sans-serif;color:#18181b;">
    @php
        $box = 'background:#ffffff;border-radius:8px;padding:16px 20px;margin-bottom:16px;line-height:1.6;';
        $answeredOn = $proposal->responded_at?->toImmutable()->setTimezone(\App\Support\Tenancy\TenantContext::timezone())->format('d M Y');
    @endphp
    <main style="max-width:800px;margin:0 auto;">
        @if ($errors->any())
            <div role="alert" style="{{ $box }}border:1px solid #dc2626;color:#991b1b;">
                @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            </div>
        @endif

        @if ($proposal->status === \App\Enums\ProposalStatus::Accepted)
            <div style="{{ $box }}border:1px solid #16a34a;">Accepted by {{ $proposal->accepted_by_name }} on {{ $answeredOn }}. Thank you: {{ $document['from']['name'] }} will be in touch about the next steps.</div>
        @elseif ($proposal->status === \App\Enums\ProposalStatus::Declined)
            <div style="{{ $box }}">This proposal was declined on {{ $answeredOn }}.</div>
        @elseif ($proposal->status === \App\Enums\ProposalStatus::Withdrawn)
            <div style="{{ $box }}">{{ $document['from']['name'] }} has withdrawn this proposal. Contact them for an up-to-date one.</div>
        @elseif ($document['expired'])
            <div style="{{ $box }}">This proposal expired on {{ $document['valid_until'] }}. Contact {{ $document['from']['name'] }} for an up-to-date one.</div>
        @endif

        @if ($proposal->status !== \App\Enums\ProposalStatus::Withdrawn)
            <x-finance.proposal-document :document="$document" />
        @endif

        @if ($open)
            <div style="display:flex;flex-wrap:wrap;gap:16px;margin-top:16px;">
                <form method="post" action="{{ request()->fullUrl() }}" style="{{ $box }}flex:1 1 320px;margin:0;">
                    @csrf
                    <input type="hidden" name="answer" value="accept">
                    <h2 style="font-size:17px;margin:0 0 8px;">Accept</h2>
                    <label for="name" style="display:block;font-size:13px;margin-bottom:4px;">Your full name</label>
                    <input id="name" name="name" value="{{ old('name') }}" maxlength="200" required autocomplete="name" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #d4d4d8;border-radius:6px;font-size:15px;">
                    <label style="display:flex;gap:8px;align-items:flex-start;margin:12px 0;font-size:14px;">
                        <input type="checkbox" name="confirm" value="1" required>
                        <span>I accept this proposal on behalf of {{ $document['client'] }}.</span>
                    </label>
                    <button type="submit" style="background:#16a34a;color:#ffffff;border:0;border-radius:6px;padding:10px 18px;font-size:15px;cursor:pointer;">Accept the proposal</button>
                </form>
                <form method="post" action="{{ request()->fullUrl() }}" style="{{ $box }}flex:1 1 320px;margin:0;">
                    @csrf
                    <input type="hidden" name="answer" value="decline">
                    <h2 style="font-size:17px;margin:0 0 8px;">Decline</h2>
                    <label for="reason" style="display:block;font-size:13px;margin-bottom:4px;">Anything you would like us to know (optional)</label>
                    <textarea id="reason" name="reason" maxlength="500" rows="3" style="width:100%;box-sizing:border-box;padding:8px;border:1px solid #d4d4d8;border-radius:6px;font-size:15px;">{{ old('reason') }}</textarea>
                    <button type="submit" style="margin-top:12px;background:#ffffff;color:#18181b;border:1px solid #a1a1aa;border-radius:6px;padding:10px 18px;font-size:15px;cursor:pointer;">Decline</button>
                </form>
            </div>
        @endif
    </main>
</body>
</html>
