<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/ping: lets a client check its key, signature and clock.
 */
class PingController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');

        return response()->json([
            'success' => true,
            'client' => $client->name,
            'kind' => $client->kind->value,
            'signature' => match ($request->attributes->get('signature_valid')) {
                true => 'valid',
                default => 'not sent',
            },
            'server_time' => now()->toIso8601String(),
        ]);
    }
}
