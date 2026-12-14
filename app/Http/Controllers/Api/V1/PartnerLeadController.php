<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\InboundChannel;
use App\Http\Controllers\Controller;
use App\Http\Responses\IntakeResponse;
use App\Models\ApiClient;
use App\Models\InboundMessage;
use App\Services\Intake\Adapters\PartnerApiAdapter;
use App\Services\Intake\InboundRecorder;
use App\Services\Intake\LeadIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/leads: partners and other systems post leads in FynnHub's
 * canonical format. The lead is attributed to the source linked to the key.
 */
class PartnerLeadController extends Controller
{
    public function __invoke(Request $request, InboundRecorder $inbox, PartnerApiAdapter $adapter, LeadIntake $intake): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $source = $client->source;

        if ($source === null) {
            return response()->json(['success' => false, 'message' => 'This API key is not linked to a lead source. Ask FynnHub support to link it.'], 403);
        }

        $claim = $inbox->claim($request, InboundChannel::Partner, $client, $source);

        if ($claim->response !== null) {
            return $claim->response;
        }

        return $inbox->complete($claim->message, function (InboundMessage $message) use ($source, $adapter, $intake): JsonResponse {
            if (! $source->is_active) {
                return IntakeResponse::sourcePaused();
            }

            $payload = $message->decodedBody();

            if ($payload === null) {
                throw ValidationException::withMessages(['body' => 'The request body must be a JSON object.']);
            }

            return IntakeResponse::make($intake->ingest($adapter->toIncomingLead($payload, $source), $message));
        });
    }
}
