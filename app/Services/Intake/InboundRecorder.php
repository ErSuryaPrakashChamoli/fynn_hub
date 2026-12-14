<?php

namespace App\Services\Intake;

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Models\ApiClient;
use App\Models\InboundMessage;
use App\Models\LeadSource;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The inbox. Every request is written to `inbound_messages` (committed)
 * before it is processed and before any reply is sent, and its reply is
 * stored so a retry with the same Idempotency-Key gets the same answer.
 */
class InboundRecorder
{
    /**
     * Request headers never stored.
     *
     * @var list<string>
     */
    private const array RedactedHeaders = ['authorization', 'cookie', 'php-auth-user', 'php-auth-pw', 'x-api-key'];

    /**
     * Top-level payload fields that change on every retry (the website stamps
     * `sent_at` per attempt) and so are left out of the request fingerprint.
     *
     * @var list<string>
     */
    private const array VolatileFields = ['sent_at'];

    public function claim(Request $request, InboundChannel $channel, ?ApiClient $client, ?LeadSource $source = null): InboxClaim
    {
        $key = $this->idempotencyKey($request);
        $hash = $this->fingerprint($request->getContent());

        if ($key !== null && $client !== null) {
            $existing = InboundMessage::query()
                ->where('api_client_id', $client->getKey())
                ->where('idempotency_key', $key)
                ->first();

            if ($existing !== null) {
                return $this->resolveExisting($existing, $request, $hash);
            }
        }

        try {
            $message = InboundMessage::query()->create([
                'channel' => $channel,
                'api_client_id' => $client?->getKey(),
                'lead_source_id' => $source?->getKey(),
                'idempotency_key' => $key,
                'event' => $this->eventName($request),
                'request_hash' => $hash,
                'method' => $request->method(),
                'path' => Str::limit($request->path(), 250, ''),
                'ip_address' => $request->ip(),
                'headers' => $this->headers($request),
                'body' => $request->getContent(),
                'signature_valid' => $request->attributes->get('signature_valid'),
                'status' => InboundStatus::Received,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return new InboxClaim(null, $this->inProgress());
        }

        return new InboxClaim($message);
    }

    /**
     * Record a message that is not tied to an HTTP request of its own (one
     * event out of a batch, one Meta lead out of a webhook). Returns the
     * existing row when the channel already holds this external id.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordPayload(InboundChannel $channel, array $payload, ?string $externalId, ?string $event = null, ?ApiClient $client = null, ?LeadSource $source = null, ?Request $request = null): InboundMessage
    {
        $attributes = [
            'api_client_id' => $client?->getKey(),
            'lead_source_id' => $source?->getKey(),
            'event' => $event,
            'method' => $request?->method() ?? 'INTERNAL',
            'path' => Str::limit($request?->path() ?? $channel->value, 250, ''),
            'ip_address' => $request?->ip(),
            'body' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'signature_valid' => $request?->attributes->get('signature_valid'),
            'status' => InboundStatus::Received,
            'received_at' => now(),
        ];

        if ($externalId === null) {
            return InboundMessage::query()->create(['channel' => $channel, ...$attributes]);
        }

        try {
            return InboundMessage::query()->firstOrCreate(['channel' => $channel, 'external_id' => $externalId], $attributes);
        } catch (UniqueConstraintViolationException) {
            return InboundMessage::query()->where('channel', $channel)->where('external_id', $externalId)->firstOrFail();
        }
    }

    /**
     * Process a claimed message and store the reply. Validation failures
     * become 422; unexpected errors become 500 (not stored, so a retry is
     * processed again); 503 parks the message as held.
     *
     * @param  Closure(InboundMessage): JsonResponse  $process
     */
    public function complete(InboundMessage $message, Closure $process): JsonResponse
    {
        $message->forceFill(['status' => InboundStatus::Processing, 'attempts' => $message->attempts + 1])->save();

        try {
            $response = $process($message);
        } catch (ValidationException $exception) {
            $response = response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], 422);
        } catch (Throwable $exception) {
            report($exception);

            $message->forceFill([
                'status' => InboundStatus::Failed,
                'status_reason' => Str::limit(class_basename($exception).': '.$exception->getMessage(), 1000),
                'processed_at' => now(),
            ])->save();

            return response()->json([
                'success' => false,
                'message' => 'FynnHub could not process this request. It has been recorded; please retry later.',
                'inbound_id' => $message->uuid,
            ], 500);
        }

        $status = $response->getStatusCode();
        $body = $response->getData(true);

        $message->forceFill([
            'status' => match (true) {
                $status === 503 => InboundStatus::Held,
                $status >= 500 => InboundStatus::Failed,
                $status >= 400 => InboundStatus::Rejected,
                default => InboundStatus::Processed,
            },
            'status_reason' => $status >= 400 ? Str::limit((string) ($body['message'] ?? ''), 1000) : null,
            'response_status' => $status < 500 ? $status : null,
            'response_body' => $status < 500 ? $body : null,
            'processed_at' => now(),
        ])->save();

        return $response;
    }

    private function resolveExisting(InboundMessage $existing, Request $request, string $hash): InboxClaim
    {
        $hasStoredReply = $existing->response_status !== null
            && in_array($existing->status, [InboundStatus::Processed, InboundStatus::Rejected], true);

        if ($hasStoredReply && hash_equals((string) $existing->request_hash, $hash)) {
            return new InboxClaim(null, $this->replay($existing));
        }

        if ($hasStoredReply && $existing->response_status < 300) {
            return new InboxClaim(null, response()->json([
                'success' => false,
                'message' => 'This Idempotency-Key was already used for a different request.',
                'duplicate' => true,
                'reference' => $existing->response_body['reference'] ?? null,
                'lead_id' => $existing->response_body['lead_id'] ?? null,
            ], 409));
        }

        $inFlight = in_array($existing->status, [InboundStatus::Received, InboundStatus::Processing], true)
            && $existing->updated_at?->gt(now()->subMinutes(2));

        if ($inFlight) {
            return new InboxClaim(null, $this->inProgress());
        }

        // Rejected with a different payload, failed, held or abandoned: process
        // this request again on the same inbox row.
        $existing->forceFill([
            'request_hash' => $hash,
            'headers' => $this->headers($request),
            'body' => $request->getContent(),
            'body_pruned_at' => null,
            'signature_valid' => $request->attributes->get('signature_valid'),
            'status' => InboundStatus::Received,
            'status_reason' => null,
            'response_status' => null,
            'response_body' => null,
            'received_at' => now(),
            'processed_at' => null,
        ])->save();

        return new InboxClaim($existing);
    }

    private function replay(InboundMessage $message): JsonResponse
    {
        return response()
            ->json([...$message->response_body ?? [], 'replayed' => true], $message->response_status)
            ->header('Idempotent-Replayed', 'true');
    }

    private function inProgress(): JsonResponse
    {
        return response()
            ->json(['success' => false, 'message' => 'A request with this Idempotency-Key is still being processed. Retry shortly.'], 429)
            ->header('Retry-After', '10');
    }

    private function idempotencyKey(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        return $key === '' ? null : Str::limit($key, 191, '');
    }

    private function eventName(Request $request): ?string
    {
        $event = $request->header('X-FynnEdge-Event') ?? $request->json('event');

        return is_string($event) && $event !== '' ? Str::limit($event, 100, '') : null;
    }

    private function fingerprint(string $body): string
    {
        $decoded = json_decode($body, true);

        if (is_array($decoded)) {
            foreach (self::VolatileFields as $field) {
                unset($decoded[$field]);
            }

            $body = (string) json_encode($decoded);
        }

        return hash('sha256', $body);
    }

    /**
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        return collect($request->headers->all())
            ->reject(fn (array $values, string $name): bool => in_array(strtolower($name), self::RedactedHeaders, true))
            ->map(fn (array $values): string => Str::limit((string) ($values[0] ?? ''), 500))
            ->all();
    }
}
