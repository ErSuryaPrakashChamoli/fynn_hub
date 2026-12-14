<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\InboundChannel;
use App\Http\Controllers\Controller;
use App\Http\Responses\IntakeResponse;
use App\Models\ApiClient;
use App\Models\InboundMessage;
use App\Models\LeadSource;
use App\Services\Intake\Adapters\WebsiteFynnOnAdapter;
use App\Services\Intake\InboundRecorder;
use App\Services\Intake\LeadIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/website/leads: the website's FynnOn module pushes leads here
 * (configuration only on the website: FYNNON_LMS_URL / TOKEN / SIGNING_SECRET).
 */
class WebsiteLeadController extends Controller
{
    public function __invoke(Request $request, InboundRecorder $inbox, WebsiteFynnOnAdapter $adapter, LeadIntake $intake): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $source = $client->source ?? LeadSource::findByCode(LeadSource::Website);

        $claim = $inbox->claim($request, InboundChannel::Website, $client, $source);

        if ($claim->response !== null) {
            return $claim->response;
        }

        return $inbox->complete($claim->message, function (InboundMessage $message) use ($source, $adapter, $intake): JsonResponse {
            if ($source === null || ! $source->is_active) {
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
