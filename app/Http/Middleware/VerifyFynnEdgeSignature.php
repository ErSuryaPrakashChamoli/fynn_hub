<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use App\Models\ApiClientSecret;
use App\Services\Security\RequestSigner;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies X-FynnEdge-Timestamp and X-FynnEdge-Signature against the
 * client's active signing secrets (two during rotation). Runs after
 * AuthenticateApiClient.
 *
 * A client with `require_signature` off may send unsigned requests (the
 * website's module only signs when a secret is configured); a signature that
 * is present must always be valid.
 */
class VerifyFynnEdgeSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $signature = (string) $request->header(RequestSigner::SignatureHeader, '');

        if ($signature === '') {
            if ($client->require_signature) {
                return $this->deny('Missing request signature. Send X-FynnEdge-Timestamp and X-FynnEdge-Signature.');
            }

            $request->attributes->set('signature_valid', null);

            return $next($request);
        }

        $timestamp = $request->header(RequestSigner::TimestampHeader);

        if (! RequestSigner::isFresh(is_string($timestamp) ? $timestamp : null)) {
            return $this->deny('Request timestamp is missing or outside the allowed window. Check the sender\'s clock.');
        }

        $signingString = RequestSigner::signingString((string) $timestamp, $request->method(), $request->getRequestUri(), $request->getContent());

        $matched = $client->activeSecrets()->first(
            fn (ApiClientSecret $secret): bool => hash_equals(RequestSigner::signature($secret->secret, $signingString), $signature),
        );

        if ($matched === null) {
            Log::warning('FynnHub API: invalid request signature.', ['api_client_id' => $client->id, 'ip' => $request->ip(), 'path' => $request->path()]);

            return $this->deny('Invalid request signature.');
        }

        if ($matched->last_used_at === null || $matched->last_used_at->lt(now()->subMinute())) {
            $matched->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('signature_valid', true);

        return $next($request);
    }

    private function deny(string $message): Response
    {
        return response()->json(['success' => false, 'message' => $message], 401);
    }
}
