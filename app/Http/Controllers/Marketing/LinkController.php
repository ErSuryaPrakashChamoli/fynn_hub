<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller;
use App\Models\MarketingMessage;
use App\Services\Marketing\LinkTracker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A link in a marketing email. The signature covers the message and the
 * address, so the redirect goes only where the email's link pointed. A
 * GET records the click; a HEAD (sent by some link checkers) does not.
 */
class LinkController extends Controller
{
    public function __invoke(Request $request, int $message, LinkTracker $links): RedirectResponse
    {
        $url = (string) $request->query('url');

        abort_unless(LinkTracker::isLink($url), 404);

        if ($request->isMethod('GET')) {
            $record = MarketingMessage::query()->withoutGlobalScopes()->find($message);

            if ($record !== null) {
                $links->record($record, $url);
            }
        }

        return redirect()->away($url);
    }
}
