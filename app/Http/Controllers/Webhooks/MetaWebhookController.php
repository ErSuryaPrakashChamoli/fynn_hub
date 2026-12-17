<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Http\Controllers\Controller;
use App\Jobs\FetchMetaLead;
use App\Models\InboundMessage;
use App\Models\MetaPage;
use App\Services\Intake\InboundRecorder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * The Meta webhook for Lead Ads (`leadgen` field of the Page object).
 *
 * GET answers Meta's subscription check (hub.challenge) when the verify
 * token matches. POST checks X-Hub-Signature-256 against the app secret,
 * records the notification and one inbox row per lead (deduplicated by
 * leadgen_id), queues the Graph API fetch, and only then answers 200.
 */
class MetaWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $expected = (string) config('fynnhub.meta.webhook_verify_token');
        $given = (string) $request->query('hub_verify_token', '');

        if ($request->query('hub_mode') === 'subscribe' && $expected !== '' && hash_equals($expected, $given)) {
            return response((string) $request->query('hub_challenge', ''), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * Whether X-Hub-Signature-256 is the HMAC-SHA256 of the raw body with
     * the Meta app secret (Lead Ads and WhatsApp sign the same way).
     */
    public static function hasValidSignature(Request $request): bool
    {
        $secret = (string) config('fynnhub.meta.app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        return $secret !== '' && $signature !== '' && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    public function receive(Request $request, InboundRecorder $inbox): Response|JsonResponse
    {
        if (! self::hasValidSignature($request)) {
            Log::warning('FynnHub Meta webhook: invalid or missing X-Hub-Signature-256.', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $request->attributes->set('signature_valid', true);
        $payload = $request->json()->all();

        // One notification can carry leads for Pages of several organizations:
        // the notification is platform-level, each lead belongs to its Page's.
        TenantContext::forget();

        $notification = $inbox->recordPayload(InboundChannel::MetaWebhook, $payload, null, 'meta.'.($payload['object'] ?? 'unknown'), request: $request);
        $queued = 0;

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);

                if (($change['field'] ?? null) !== 'leadgen' || blank($value['leadgen_id'] ?? null)) {
                    continue;
                }

                $organizationId = MetaPage::query()->where('page_id', (string) ($value['page_id'] ?? $entry['id'] ?? ''))->value('organization_id');

                $message = TenantContext::run($organizationId, fn (): InboundMessage => $inbox->recordPayload(InboundChannel::MetaLead, $value, (string) $value['leadgen_id'], 'leadgen', request: $request));

                if ($message->wasRecentlyCreated) {
                    FetchMetaLead::dispatch($message->getKey());
                    $queued++;
                }
            }
        }

        $notification->forceFill([
            'status' => InboundStatus::Processed,
            'status_reason' => $queued.' lead(s) queued for retrieval.',
            'processed_at' => now(),
        ])->save();

        return response('EVENT_RECEIVED', 200);
    }
}
