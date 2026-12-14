<?php

namespace App\Http\Controllers\Mock;

use App\Http\Controllers\Controller;
use App\Services\Lms\FakeLmsClient;
use App\Services\Outbound\RemoteResponse;
use App\Services\Security\RequestSigner;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A local stand-in for the FYNN-ON LMS API that FynnHub expects (see
 * docs/api/openapi.yaml, "LMS API required from FYNN-ON"). It checks the
 * bearer key and HMAC signature exactly as the real LMS must, then answers
 * like FakeLmsClient. Registered only outside production, when
 * FYNNHUB_MOCKS_ENABLED=true. It is a SIMULATION: it proves FynnHub's
 * HTTP client against the contract, not that FYNN-ON implements it.
 */
class MockLmsController extends Controller
{
    public function __construct(private FakeLmsClient $lms) {}

    public function store(Request $request): JsonResponse
    {
        if (($denied = $this->authenticate($request)) !== null) {
            return $denied;
        }

        $key = (string) $request->header('Idempotency-Key');

        if ($key === '') {
            return response()->json(['message' => 'Idempotency-Key header is required.'], 400);
        }

        return $this->respond($this->lms->createLead($request->json()->all(), $key));
    }

    public function show(Request $request, string $centralLeadId): JsonResponse
    {
        return $this->authenticate($request) ?? $this->respond($this->lms->showLead($centralLeadId));
    }

    public function index(Request $request): JsonResponse
    {
        $since = $request->query('updated_since');

        return $this->authenticate($request) ?? $this->respond($this->lms->listLeads(
            is_string($since) && $since !== '' ? CarbonImmutable::parse($since) : null,
            $request->query('cursor'),
            (int) $request->query('limit', 100),
        ));
    }

    public function events(Request $request, string $centralLeadId): JsonResponse
    {
        return $this->authenticate($request) ?? $this->respond($this->lms->leadEvents($centralLeadId, (int) $request->query('after_sequence', 0)));
    }

    public function health(Request $request): JsonResponse
    {
        return $this->authenticate($request) ?? $this->respond($this->lms->health());
    }

    private function authenticate(Request $request): ?JsonResponse
    {
        $key = (string) config('fynnhub.mocks.lms_api_key');
        $secret = (string) config('fynnhub.mocks.lms_signing_secret');
        $timestamp = $request->header(RequestSigner::TimestampHeader);

        if ($key === '' || ! hash_equals($key, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Invalid API key.'], 401);
        }

        if (! RequestSigner::isFresh(is_string($timestamp) ? $timestamp : null)) {
            return response()->json(['message' => 'Missing or stale timestamp.'], 401);
        }

        $expected = RequestSigner::signature($secret, RequestSigner::signingString((string) $timestamp, $request->method(), $request->getRequestUri(), $request->getContent()));

        if (! hash_equals($expected, (string) $request->header(RequestSigner::SignatureHeader))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        return null;
    }

    private function respond(RemoteResponse $response): JsonResponse
    {
        return response()->json($response->json ?? ['message' => $response->error], $response->status ?? 503);
    }
}
