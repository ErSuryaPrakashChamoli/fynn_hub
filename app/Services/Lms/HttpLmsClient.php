<?php

namespace App\Services\Lms;

use App\Enums\Integration;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Models\IntegrationConnection;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use App\Services\Security\RequestSigner;
use App\Support\Security\OutboundUrlGuard;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Calls an organization's FYNN-ON LMS over HTTPS with a Bearer key, an
 * Idempotency-Key on writes and a FynnEdge HMAC signature on every request.
 * The URL and credentials come from the connection it is given (through()),
 * or the current organization's own, read at call time; never from global
 * settings. A 2xx without the field the contract requires of that answer is
 * unexpected, not a success: usually the URL is not the LMS's API.
 */
class HttpLmsClient implements LmsClient
{
    private ?IntegrationConnection $given = null;

    public function __construct(private HttpCallLogger $logger) {}

    /**
     * This client, making every call through the connection.
     */
    public function through(IntegrationConnection $connection): self
    {
        $client = clone $this;
        $client->given = $connection;

        return $client;
    }

    public function isConfigured(): bool
    {
        return $this->connection() !== null;
    }

    /**
     * The connection to call through, when it is a usable FYNN-ON one.
     */
    private function connection(): ?IntegrationConnection
    {
        $connection = $this->given ?? IntegrationConnection::forCurrentTenant(IntegrationType::Lms);

        return $connection?->provider === IntegrationProvider::FynnOn && $connection->isUsable() ? $connection : null;
    }

    public function createLead(array $payload, string $idempotencyKey): RemoteResponse
    {
        return $this->send('POST', $this->path('create_lead'), 'create_lead', $payload, [
            'Idempotency-Key' => $idempotencyKey,
            'X-FynnEdge-Event' => 'lead.create',
        ]);
    }

    public function showLead(string $centralLeadId): RemoteResponse
    {
        return $this->send('GET', $this->path('show_lead', ['central_lead_id' => $centralLeadId]), 'show_lead', expects: 'state');
    }

    public function listLeads(?CarbonInterface $updatedSince = null, ?string $cursor = null, int $limit = 100): RemoteResponse
    {
        $query = array_filter([
            'updated_since' => $updatedSince?->toIso8601ZuluString(),
            'cursor' => $cursor,
            'limit' => $limit,
        ], fn (mixed $value): bool => $value !== null);

        return $this->send('GET', $this->path('list_leads').'?'.http_build_query($query), 'list_leads', expects: 'data');
    }

    public function leadEvents(string $centralLeadId, int $afterSequence = 0): RemoteResponse
    {
        return $this->send('GET', $this->path('lead_events', ['central_lead_id' => $centralLeadId]).'?after_sequence='.$afterSequence, 'lead_events', expects: 'data');
    }

    public function health(): RemoteResponse
    {
        return $this->send('GET', $this->path('health'), 'health', expects: 'status');
    }

    /**
     * Only when the organization has confirmed, in its connection settings,
     * that its LMS implements L6–L7. FYNN-ON does not yet.
     */
    public function supportsAssignment(): bool
    {
        return $this->connection()?->setting('assignment_api') === true;
    }

    public function assignmentCandidates(string $centralLeadId, array $criteria = []): RemoteResponse
    {
        $query = http_build_query(['central_lead_id' => $centralLeadId, ...array_filter($criteria, fn (mixed $value): bool => $value !== null)]);

        return $this->send('GET', $this->path('assignment_candidates').'?'.$query, 'assignment_candidates', expects: 'candidates');
    }

    public function requestAssignment(string $centralLeadId, array $payload, string $idempotencyKey): RemoteResponse
    {
        return $this->send('POST', $this->path('request_assignment', ['central_lead_id' => $centralLeadId]), 'request_assignment', $payload, [
            'Idempotency-Key' => $idempotencyKey,
            'X-FynnEdge-Event' => 'lead.assign',
        ], 'assigned');
    }

    /**
     * @param  array<string, string>  $replacements
     */
    private function path(string $name, array $replacements = []): string
    {
        $path = (string) config("fynnhub.lms.paths.{$name}");

        foreach ($replacements as $key => $value) {
            $path = str_replace('{'.$key.'}', rawurlencode($value), $path);
        }

        return $path;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, string>  $headers
     * @param  string|null  $expects  the field without which a 2xx is not the LMS's answer
     */
    private function send(string $method, string $pathWithQuery, string $operation, ?array $payload = null, array $headers = [], ?string $expects = null): RemoteResponse
    {
        $connection = $this->connection();

        if ($connection === null) {
            return new RemoteResponse(null, error: 'This organization has no enabled, complete LMS connection.');
        }

        $baseUrl = rtrim((string) $connection->base_url, '/');
        $basePath = (string) parse_url($baseUrl, PHP_URL_PATH);
        $url = $baseUrl.$pathWithQuery;

        if (($problem = OutboundUrlGuard::problem($url)) !== null) {
            $result = new RemoteResponse(null, error: 'Blocked LMS URL: '.$problem);
            $this->logger->record(Integration::Lms, $operation, $method, $url, null, 0, false, $result->error);

            return $result;
        }

        $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $headers += RequestSigner::headers((string) $connection->credential('signing_secret'), $method, $basePath.$pathWithQuery, $body);

        $started = hrtime(true);

        try {
            $request = Http::withToken((string) $connection->credential('api_key'))
                ->withHeaders($headers)
                ->withUserAgent('FynnHub/1.0')
                ->withoutRedirecting()
                ->acceptJson()
                ->timeout((int) $connection->setting('timeout', config('fynnhub.lms.timeout')))
                ->connectTimeout((int) config('fynnhub.lms.connect_timeout'));

            $response = $body === ''
                ? $request->send($method, $url)
                : $request->withBody($body, 'application/json')->send($method, $url);

            $json = $response->json();
            $isUnexpected = $response->successful() && $expects !== null && ! isset($json[$expects]);
            $result = new RemoteResponse(
                $response->status(),
                is_array($json) ? $json : null,
                $this->elapsed($started),
                match (true) {
                    $isUnexpected => "LMS answered {$response->status()} without \"{$expects}\", so this is not the answer its API should give. Check the connection's URL.",
                    $response->successful() => null,
                    default => $this->describe($response->status(), is_array($json) ? $json : null, $response->body()),
                },
                $isUnexpected,
            );
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach the LMS: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::Lms, $operation, $method, $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    private function describe(int $status, ?array $json, string $body): string
    {
        $message = $json['message'] ?? $json['error'] ?? null;

        return 'LMS answered '.$status.(is_string($message) && $message !== '' ? ': '.Str::limit(strip_tags($message), 300) : ($json === null ? ' (not JSON): '.Str::limit(strip_tags($body), 200) : '.'));
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
