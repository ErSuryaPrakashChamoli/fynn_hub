<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Website\WebsiteEventCollector;
use App\Services\Website\WebsiteSnippet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Public endpoints for the website snippet: the script itself, and the
 * events it reports. No API key: a site is named by its public site key and
 * accepted only from its own origins. Events are sent as a text/plain
 * beacon so browsers send them without a CORS preflight.
 */
class CollectController extends Controller
{
    public function script(string $siteKey, WebsiteSnippet $snippet): Response
    {
        $script = $snippet->script($siteKey);
        $headers = ['Content-Type' => 'application/javascript; charset=utf-8'];

        if ($script === null) {
            return response('/* FLI: this site is not active. */', 404, [...$headers, 'Cache-Control' => 'no-store']);
        }

        return response($script, 200, [...$headers, 'Cache-Control' => 'public, max-age='.(int) config('fynnhub.website.script_cache_seconds')]);
    }

    public function store(Request $request, WebsiteEventCollector $collector): Response|JsonResponse
    {
        $body = $request->getContent();

        if (strlen($body) > (int) config('fynnhub.website.collect_max_body_bytes')) {
            return response()->json(['message' => 'Too many events in one request.'], 413);
        }

        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Send the events as JSON.'], 422);
        }

        $collector->collect($payload, $request->headers->get('Origin'), $request->userAgent());

        return response()->noContent();
    }
}
