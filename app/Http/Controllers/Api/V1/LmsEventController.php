<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\InboundChannel;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessLmsEvent;
use App\Models\ApiClient;
use App\Services\Intake\InboundRecorder;
use App\Services\Lms\LmsEventProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/v1/lms/events: FYNN-ON posts lifecycle events here, one event
 * or {"events": [...]} with up to 100. Each event is recorded (deduplicated
 * by event_id) before the reply is sent, then processed in the background.
 *
 * Reply 202: {"accepted": [ids], "duplicates": [ids], "rejected": [{...}]}.
 * Reply 422 when no event was valid.
 */
class LmsEventController extends Controller
{
    public function __invoke(Request $request, InboundRecorder $inbox): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $payload = $request->json()->all();
        $events = isset($payload['events']) && is_array($payload['events']) ? $payload['events'] : [$payload];

        if (count($events) === 0 || count($events) > 100) {
            return response()->json(['success' => false, 'message' => 'Send between 1 and 100 events.'], 422);
        }

        $accepted = [];
        $duplicates = [];
        $rejected = [];

        foreach (array_values($events) as $index => $event) {
            $validator = Validator::make(is_array($event) ? $event : [], [
                'event_id' => ['required', 'string', 'max:100'],
                'event_type' => ['required', 'string', 'max:60', 'regex:/^[a-z_]+\.[a-z_]+$/'],
                'event_version' => ['nullable'],
                'occurred_at' => ['required', 'date'],
                'central_lead_id' => ['required', 'string', 'size:26'],
                'sequence' => ['required', 'integer', 'min:1'],
                'lms_record_type' => ['nullable', 'string', 'max:50'],
                'lms_record_id' => ['nullable'],
                'data' => ['nullable', 'array'],
                'state' => ['nullable', 'array'],
            ]);

            if ($validator->fails()) {
                $rejected[] = ['index' => $index, 'event_id' => is_array($event) ? ($event['event_id'] ?? null) : null, 'errors' => $validator->errors()->toArray()];

                continue;
            }

            $message = $inbox->recordPayload(InboundChannel::LmsEvent, $event, LmsEventProcessor::externalId($client->lmsScope(), (string) $event['event_id']), (string) $event['event_type'], $client, request: $request);

            if (! $message->wasRecentlyCreated) {
                $duplicates[] = $event['event_id'];

                continue;
            }

            $accepted[] = $event['event_id'];

            ProcessLmsEvent::dispatch($message->getKey());
        }

        return response()->json([
            'success' => $accepted !== [] || $duplicates !== [],
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'rejected' => $rejected,
        ], $accepted === [] && $duplicates === [] ? 422 : 202);
    }
}
