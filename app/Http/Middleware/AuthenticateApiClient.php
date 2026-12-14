<?php

namespace App\Http\Middleware;

use App\Enums\ApiAbility;
use App\Models\ApiClient;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a machine client by its Bearer API key (stored as a SHA-256
 * hash), checks its IP allow-list and the abilities the route requires, and
 * puts the client on the request as the `api_client` attribute.
 *
 * Usage: `fynnhub.client:leads:create`.
 */
class AuthenticateApiClient
{
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return $this->deny(401, 'Missing API key. Send it as "Authorization: Bearer <key>".');
        }

        $client = ApiClient::query()
            ->with(['secrets', 'source'])
            ->where('key_hash', ApiClient::hashKey($token))
            ->first();

        if ($client === null || ! $client->isUsable()) {
            Log::warning('FynnHub API: rejected an unknown, inactive or revoked API key.', ['ip' => $request->ip(), 'path' => $request->path()]);

            return $this->deny(401, 'Invalid API key.');
        }

        if (! $client->allowsIp($request->ip())) {
            Log::warning('FynnHub API: request from an IP address outside the client allow-list.', ['api_client_id' => $client->id, 'ip' => $request->ip()]);

            return $this->deny(403, 'This IP address is not allowed to use this API key.');
        }

        foreach ($abilities as $ability) {
            if (! $client->allows(ApiAbility::from($ability))) {
                return $this->deny(403, 'This API key may not use this endpoint.');
            }
        }

        $request->attributes->set('api_client', $client);

        if ($client->last_used_at === null || $client->last_used_at->lt(now()->subMinute())) {
            $client->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        return $next($request);
    }

    private function deny(int $status, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
