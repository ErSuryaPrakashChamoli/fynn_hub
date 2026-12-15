<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Models\MarketingMessage;
use App\Services\Consent\ConsentLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The unsubscribe link in a marketing message. The link is signed, so it
 * names one message and cannot be guessed. Opening it asks for a
 * confirmation (link scanners only open links); a POST, from the page or
 * from a mail client's one-click unsubscribe (RFC 8058), withdraws the
 * person's marketing consent on that message's channel.
 */
class UnsubscribeController extends Controller
{
    public function show(int $message): View
    {
        $record = $this->message($message);

        return view('marketing.unsubscribe', [
            'organization' => $record->organization?->name,
            'channel' => $record->channel->getLabel(),
            'done' => false,
        ]);
    }

    public function store(Request $request, int $message, ConsentLedger $consents): View|Response
    {
        $record = $this->message($message);

        TenantContext::run($record->organization_id, fn () => $consents->recordUnsubscribe($record));

        if ($request->input('List-Unsubscribe') === 'One-Click') {
            return response('', 200);
        }

        return view('marketing.unsubscribe', [
            'organization' => $record->organization?->name,
            'channel' => $record->channel->getLabel(),
            'done' => true,
        ]);
    }

    private function message(int $id): MarketingMessage
    {
        return MarketingMessage::query()->withoutGlobalScopes()->with('organization')->findOrFail($id);
    }
}
