<?php

namespace App\Http\Responses;

use App\Services\Intake\IntakeResult;
use Illuminate\Http\JsonResponse;

/**
 * The reply to a lead submission. Compatible with the website's FynnOn
 * module, which counts a lead as delivered when a 2xx reply carries
 * `reference` / `lead_id`, and reads `duplicate`.
 */
final class IntakeResponse
{
    public static function make(IntakeResult $result): JsonResponse
    {
        $lead = $result->lead;

        return response()->json([
            'success' => true,
            'reference' => $lead->central_lead_id,
            'lead_id' => $lead->central_lead_id,
            'central_lead_id' => $lead->central_lead_id,
            'fynnhub_reference' => $lead->reference,
            'duplicate' => $result->isDuplicate(),
            'distribution_status' => $lead->distribution_status->value,
            'replayed' => false,
        ], $result->created ? 201 : 200);
    }

    public static function sourcePaused(): JsonResponse
    {
        return response()
            ->json(['success' => false, 'message' => 'FynnHub is not accepting leads from this source right now. Retry later.'], 503)
            ->header('Retry-After', '300');
    }
}
