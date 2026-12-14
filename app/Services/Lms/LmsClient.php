<?php

namespace App\Services\Lms;

use App\Services\Outbound\RemoteResponse;
use Carbon\CarbonInterface;

/**
 * The FYNN-ON LMS API that FynnHub needs (contract v1, see
 * docs/api/openapi.yaml and docs/EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md).
 * The LMS does not expose it yet; HttpLmsClient speaks it, FakeLmsClient
 * simulates it for local testing.
 */
interface LmsClient
{
    public function isConfigured(): bool;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createLead(array $payload, string $idempotencyKey): RemoteResponse;

    public function showLead(string $centralLeadId): RemoteResponse;

    public function listLeads(?CarbonInterface $updatedSince = null, ?string $cursor = null, int $limit = 100): RemoteResponse;

    public function leadEvents(string $centralLeadId, int $afterSequence = 0): RemoteResponse;

    public function health(): RemoteResponse;
}
