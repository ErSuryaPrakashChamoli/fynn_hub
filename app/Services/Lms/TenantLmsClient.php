<?php

namespace App\Services\Lms;

use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Models\IntegrationConnection;
use App\Services\Outbound\RemoteResponse;
use Carbon\CarbonInterface;

/**
 * The LmsClient the application uses: routes every call to the current
 * organization's own LMS connection (FYNN-ON over HTTP, or the simulator
 * outside production). With no usable connection nothing is sent, so one
 * tenant's leads can never reach another tenant's LMS.
 */
class TenantLmsClient implements LmsClient
{
    public function __construct(private HttpLmsClient $http, private FakeLmsClient $simulated) {}

    public function isConfigured(): bool
    {
        return $this->client() !== null;
    }

    public function createLead(array $payload, string $idempotencyKey): RemoteResponse
    {
        return $this->client()?->createLead($payload, $idempotencyKey) ?? $this->notConnected();
    }

    public function showLead(string $centralLeadId): RemoteResponse
    {
        return $this->client()?->showLead($centralLeadId) ?? $this->notConnected();
    }

    public function listLeads(?CarbonInterface $updatedSince = null, ?string $cursor = null, int $limit = 100): RemoteResponse
    {
        return $this->client()?->listLeads($updatedSince, $cursor, $limit) ?? $this->notConnected();
    }

    public function leadEvents(string $centralLeadId, int $afterSequence = 0): RemoteResponse
    {
        return $this->client()?->leadEvents($centralLeadId, $afterSequence) ?? $this->notConnected();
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
        return $this->client()?->assignmentCandidates($centralLeadId, $criteria) ?? $this->notConnected();
    }

    public function requestAssignment(string $centralLeadId, array $payload, string $idempotencyKey): RemoteResponse
    {
        return $this->client()?->requestAssignment($centralLeadId, $payload, $idempotencyKey) ?? $this->notConnected();
    }

    private function client(): ?LmsClient
    {
        $connection = IntegrationConnection::forCurrentTenant(IntegrationType::Lms);

        if ($connection === null || ! $connection->isUsable()) {
            return null;
        }

        return match ($connection->provider) {
            IntegrationProvider::Simulated => $this->simulated,
            IntegrationProvider::FynnOn => $this->http,
            default => null,
        };
    }

    private function notConnected(): RemoteResponse
    {
        return new RemoteResponse(null, error: 'This organization has no enabled, complete LMS connection.');
    }
}
