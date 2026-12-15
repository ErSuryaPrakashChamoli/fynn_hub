<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\ApiClientKind;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Http\Controllers\Controller;
use App\Http\Responses\IntakeResponse;
use App\Models\ApiClient;
use App\Models\InboundMessage;
use App\Models\LeadSource;
use App\Services\Intake\Adapters\GoogleAdsLeadAdapter;
use App\Services\Intake\InboundRecorder;
use App\Services\Intake\LeadIntake;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * The Google Ads lead form webhook. Google posts one lead per request with
 * the advertiser's key in `google_key`; the key is an API client of the
 * Google Ads kind, which decides the organization and the lead source.
 *
 * The key is removed before the lead is recorded. Google may deliver a lead
 * more than once, so leads are deduplicated by `lead_id`. Test leads
 * ("Send test data") are read and recorded but never become leads.
 *
 * Replies follow Google's contract: 200 with `{}` when the lead is stored,
 * 4xx with a message when it must not be resent, 5xx when Google should
 * retry.
 */
class GoogleAdsLeadController extends Controller
{
    /**
     * A lead is a few hundred bytes; anything far larger is not one.
     */
    public const int MaxBodyBytes = 65_536;

    public function __invoke(Request $request, InboundRecorder $inbox, GoogleAdsLeadAdapter $adapter, LeadIntake $intake): JsonResponse
    {
        if (strlen($request->getContent()) > self::MaxBodyBytes) {
            return $this->reply(413, 'The request body is too large.');
        }

        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || array_is_list($payload)) {
            return $this->reply(400, 'The request body must be a JSON object.');
        }

        // Google's own samples spell the field both ways.
        $key = $payload['google_key'] ?? $payload['Google_key'] ?? null;

        if (! is_string($key) || $key === '') {
            return $this->reply(401, 'Missing google_key.');
        }

        $client = ApiClient::query()
            ->withoutGlobalScopes()
            ->with(['source' => fn ($query) => $query->withoutGlobalScopes(), 'organization'])
            ->where('key_hash', ApiClient::hashKey($key))
            ->where('kind', ApiClientKind::GoogleAds)
            ->first();

        if ($client === null || ! $client->isUsable() || $client->organization?->isActive() !== true) {
            Log::warning('FynnHub Google Ads webhook: rejected an unknown, inactive or revoked key.', ['ip' => $request->ip()]);

            return $this->reply(401, 'Invalid google_key.');
        }

        if (! $client->allowsIp($request->ip())) {
            Log::warning('FynnHub Google Ads webhook: request from an IP address outside the client allow-list.', ['api_client_id' => $client->id, 'ip' => $request->ip()]);

            return $this->reply(403, 'This IP address is not allowed to use this key.');
        }

        $source = $client->source;

        if ($source === null) {
            return $this->reply(403, 'This key is not linked to a lead source.');
        }

        TenantContext::set($client->organization_id);
        TenantContext::restrictToWorkspaces($client->workspace_id === null ? null : [$client->workspace_id]);

        if ($client->last_used_at === null || $client->last_used_at->lt(now()->subMinute())) {
            $client->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        $lead = Arr::except($payload, ['google_key', 'Google_key']);

        if (GoogleAdsLeadAdapter::isTest($lead)) {
            return $this->recordTest($lead, $client, $source, $request, $inbox, $adapter);
        }

        $leadId = $lead['lead_id'] ?? null;

        if (! is_string($leadId) || $leadId === '' || mb_strlen($leadId) > 191) {
            return $this->reply(400, 'lead_id must be a string of at most 191 characters.');
        }

        $message = $inbox->recordPayload(InboundChannel::GoogleAdsLead, $lead, $leadId, 'google_ads.lead', $client, $source, $request);

        if (! $message->wasRecentlyCreated) {
            $earlier = $this->earlierDelivery($message);

            if ($earlier !== null) {
                return $earlier;
            }
        }

        $response = $inbox->complete($message, function (InboundMessage $message) use ($source, $adapter, $intake): JsonResponse {
            if (! $source->is_active) {
                return IntakeResponse::sourcePaused();
            }

            return IntakeResponse::make($intake->ingest($adapter->toIncomingLead((array) $message->decodedBody(), $source), $message));
        });

        return $this->translate($response);
    }

    /**
     * The answer to a lead already recorded: stored leads are acknowledged
     * again, refused ones refused again, one still being processed is
     * retried later. A failed, held or abandoned one is processed again.
     */
    private function earlierDelivery(InboundMessage $message): ?JsonResponse
    {
        return match (true) {
            $message->status === InboundStatus::Processed => $this->reply(200),
            $message->status === InboundStatus::Rejected => $this->reply((int) ($message->response_status ?? 400), (string) $message->status_reason),
            in_array($message->status, [InboundStatus::Received, InboundStatus::Processing], true)
                && $message->updated_at?->gt(now()->subMinutes(2)) === true => $this->reply(503, 'This lead is being processed. Retry later.')->header('Retry-After', '60'),
            default => null,
        };
    }

    /**
     * A test lead is read with the source's mappings, so a mapping problem
     * shows in Google Ads straight away, and recorded without a lead.
     *
     * @param  array<string, mixed>  $lead
     */
    private function recordTest(array $lead, ApiClient $client, LeadSource $source, Request $request, InboundRecorder $inbox, GoogleAdsLeadAdapter $adapter): JsonResponse
    {
        $message = $inbox->recordPayload(InboundChannel::GoogleAdsLead, $lead, null, 'google_ads.test', $client, $source, $request);

        try {
            $incoming = $adapter->toIncomingLead($lead, $source);
        } catch (ValidationException $exception) {
            $message->forceFill([
                'status' => InboundStatus::Rejected,
                'status_reason' => 'Test lead: '.$exception->getMessage(),
                'response_status' => 400,
                'processed_at' => now(),
            ])->save();

            return $this->reply(400, $exception->getMessage());
        }

        $found = array_keys(array_filter([
            'name' => $incoming->name,
            'mobile' => $incoming->mobile,
            'email' => $incoming->email,
        ]));

        $message->forceFill([
            'status' => InboundStatus::Processed,
            'status_reason' => 'Test lead from Google Ads, not stored as a lead. Read: '.($found === [] ? 'no name, mobile or email' : implode(', ', $found)).'.',
            'response_status' => 200,
            'processed_at' => now(),
        ])->save();

        return $this->reply(200);
    }

    /**
     * Google reads only the status: 2xx stored, 4xx do not resend, 5xx
     * resend later.
     */
    private function translate(JsonResponse $response): JsonResponse
    {
        $status = $response->getStatusCode();

        if ($status < 300) {
            return $this->reply(200);
        }

        $reply = $this->reply($status >= 500 && $status !== 503 ? 500 : $status, (string) ($response->getData(true)['message'] ?? 'The lead was not accepted.'));

        if ($response->headers->has('Retry-After')) {
            $reply->header('Retry-After', (string) $response->headers->get('Retry-After'));
        }

        return $reply;
    }

    private function reply(int $status, ?string $message = null): JsonResponse
    {
        return response()->json($message === null ? new stdClass : ['message' => $message], $status);
    }
}
