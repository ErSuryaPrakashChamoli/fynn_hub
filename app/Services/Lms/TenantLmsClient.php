<?php

namespace App\Services\Lms;

use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Services\Outbound\RemoteResponse;
use App\Support\Tenancy\WorkspaceScope;
use Carbon\CarbonInterface;

/**
 * The LmsClient the application uses: sends every call to the right LMS
 * connection of the current organization (FYNN-ON over HTTP, or the
 * simulator outside production). A call about a lead goes to the LMS the
 * lead belongs with, its client's own or the organization's; a call about
 * no lead to the organization's. through() and forLead() give a client for
 * one LMS only. With no usable connection nothing is sent, so one tenant's
 * or client's leads can never reach another's LMS.
 */
class TenantLmsClient implements LmsClient
{
    /**
     * Whether every call goes through $connection (or nowhere, when null).
     */
    private bool $isBound = false;

    private ?IntegrationConnection $connection = null;

    public function __construct(private HttpLmsClient $http, private FakeLmsClient $simulated) {}

    /**
     * This client, making every call through one connection.
     */
    public function through(?IntegrationConnection $connection): self
    {
        $client = clone $this;
        $client->isBound = true;
        $client->connection = $connection;

        return $client;
    }

    /**
     * This client, making every call to the LMS the lead belongs with.
     */
    public function forLead(Lead $lead): self
    {
        return $this->through(IntegrationConnection::forLead(IntegrationType::Lms, $lead));
    }

    public function isConfigured(): bool
    {
        return $this->client() !== null;
    }

    public function createLead(array $payload, string $idempotencyKey): RemoteResponse
    {
        return $this->client((string) ($payload['central_lead_id'] ?? ''))?->createLead($payload, $idempotencyKey) ?? $this->notConnected();
    }

    public function showLead(string $centralLeadId): RemoteResponse
    {
        return $this->client($centralLeadId)?->showLead($centralLeadId) ?? $this->notConnected();
    }

    public function listLeads(?CarbonInterface $updatedSince = null, ?string $cursor = null, int $limit = 100): RemoteResponse
    {
        return $this->client()?->listLeads($updatedSince, $cursor, $limit) ?? $this->notConnected();
    }

    public function leadEvents(string $centralLeadId, int $afterSequence = 0): RemoteResponse
    {
        return $this->client($centralLeadId)?->leadEvents($centralLeadId, $afterSequence) ?? $this->notConnected();
    }

    public function health(): RemoteResponse
    {
        return $this->client()?->health() ?? $this->notConnected();
    }

    public function supportsAssignment(): bool
    {
        return $this->client()?->supportsAssignment() === true;
    }

    public function assignmentCandidates(string $centralLeadId, array $criteria = []): RemoteResponse
    {
        return $this->client($centralLeadId)?->assignmentCandidates($centralLeadId, $criteria) ?? $this->notConnected();
    }

    public function requestAssignment(string $centralLeadId, array $payload, string $idempotencyKey): RemoteResponse
    {
        return $this->client($centralLeadId)?->requestAssignment($centralLeadId, $payload, $idempotencyKey) ?? $this->notConnected();
    }

    private function client(?string $centralLeadId = null): ?LmsClient
    {
        $connection = $this->isBound ? $this->connection : $this->connectionOf($centralLeadId);

        if ($connection === null || ! $connection->isUsable()) {
            return null;
        }

        return match ($connection->provider) {
            IntegrationProvider::Simulated => $this->simulated->through($connection),
            IntegrationProvider::FynnOn => $this->http->through($connection),
            default => null,
        };
    }

    /**
     * The connection of the LMS the lead belongs with; the organization's
     * for no lead, or one FLI does not know.
     */
    private function connectionOf(?string $centralLeadId): ?IntegrationConnection
    {
        $lead = $centralLeadId === null ? null : Lead::query()->withoutGlobalScope(WorkspaceScope::class)->where('central_lead_id', $centralLeadId)->first();

        return $lead === null
            ? IntegrationConnection::forCurrentTenant(IntegrationType::Lms)
            : IntegrationConnection::forLead(IntegrationType::Lms, $lead);
    }

    private function notConnected(): RemoteResponse
    {
        return new RemoteResponse(null, error: 'This organization has no enabled, complete LMS connection.');
    }
}
