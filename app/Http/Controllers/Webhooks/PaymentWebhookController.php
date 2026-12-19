<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessPaymentEvent;
use App\Services\Intake\InboundRecorder;
use App\Services\Payments\SubscriptionPayments;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Notifications of the payment provider. One without the provider's
 * signature is refused. The rest are recorded once by their ID, without
 * the payer's contact details, and followed up by a job, so the answer
 * comes well within the provider's few seconds.
 */
class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, SubscriptionPayments $payments, InboundRecorder $inbox): JsonResponse
    {
        $provider = $payments->provider();

        if ($provider === null || ! $provider->hasSigned($request)) {
            Log::warning('FynnHub payment webhook: invalid or missing signature.', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $request->attributes->set('signature_valid', true);
        TenantContext::forget();

        $event = $provider->event($request);
        $message = $inbox->recordPayload(InboundChannel::PaymentWebhook, ['provider' => $provider->name(), ...$event->summary()], "{$provider->name()}:{$event->id}", $event->name, request: $request);

        if ($message->wasRecentlyCreated || $message->status === InboundStatus::Failed) {
            ProcessPaymentEvent::dispatch($message->getKey());
        }

        return response()->json(['received' => true]);
    }
}
