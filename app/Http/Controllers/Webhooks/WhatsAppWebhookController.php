<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Http\Controllers\Controller;
use App\Services\Intake\InboundRecorder;
use App\Services\Marketing\WhatsApp\WhatsAppEvents;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * The WhatsApp Cloud API webhook (`whatsapp_business_account` object,
 * `messages` and `user_preferences` fields). GET is Meta's subscription
 * check, answered as for Lead Ads. POST checks X-Hub-Signature-256 against
 * the Meta app secret, keeps the notification as counts only (it carries
 * phone numbers and message text), applies it, and only then answers 200;
 * an error answers 500 so Meta sends it again, and what was already
 * applied is not applied twice.
 */
class WhatsAppWebhookController extends Controller
{
    public function receive(Request $request, InboundRecorder $inbox, WhatsAppEvents $events): Response|JsonResponse
    {
        if (! MetaWebhookController::hasValidSignature($request)) {
            Log::warning('FynnHub WhatsApp webhook: invalid or missing X-Hub-Signature-256.', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $request->attributes->set('signature_valid', true);
        $payload = $request->json()->all();

        // One notification can concern numbers of several organizations:
        // it is platform-level, each change belongs to its number's.
        TenantContext::forget();

        $summary = WhatsAppEvents::summary($payload);
        $notification = $inbox->recordPayload(InboundChannel::WhatsAppWebhook, $summary, null, 'whatsapp.'.$summary['object'], request: $request);
        $counts = $events->handle($payload, $request);

        $notification->forceFill([
            'status' => InboundStatus::Processed,
            'status_reason' => "{$counts['applied']} applied, {$counts['duplicates']} already received, {$counts['opt_outs']} opt-out(s), {$counts['ignored']} ignored.",
            'processed_at' => now(),
        ])->save();

        return response('EVENT_RECEIVED', 200);
    }
}
