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

    /**
     * Whether this LMS offers the assignment API (contract L6–L7): eligible
     * employees with capacity, and assignment requests it confirms or
     * refuses. Without it, the LMS assigns leads by its own rules.
     */
    public function supportsAssignment(): bool;

    /**
     * L6: the employees who may work this lead, with their capacity.
     *
     * @param  array<string, scalar|null>  $criteria
     */
    public function assignmentCandidates(string $centralLeadId, array $criteria = []): RemoteResponse;

    /**
     * L7: ask the LMS to assign the lead to an employee (or, with no
     * employee, to assign it by its own rules). The LMS answers 200 with
     * the assignee, or 409 with a reason code when it refuses.
     *
     * @param  array<string, mixed>  $payload
     */
    public function requestAssignment(string $centralLeadId, array $payload, string $idempotencyKey): RemoteResponse;
}
