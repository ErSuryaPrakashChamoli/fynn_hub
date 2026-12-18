<?php

namespace App\Services\Website;

use App\Enums\Integration;
use App\Enums\IntegrationType;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use App\Services\Security\RequestSigner;
use App\Support\Security\OutboundUrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Pushes a lead's status updates to the website of its client, or the
 * organization's when the client has no "website status push" connection of
 * its own (decision D17). FynnEdge's website has no endpoint for this yet
 * (requirement W3).
 */
class WebsiteStatusClient
{
    public function __construct(private HttpCallLogger $logger) {}

    /**
     * The website connection for the lead's updates, when it can be used.
     */
    public static function connection(Lead $lead): ?IntegrationConnection
    {
        $connection = IntegrationConnection::forLead(IntegrationType::Website, $lead);

        return $connection !== null && $connection->isUsable() ? $connection : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function push(Lead $lead, array $payload, string $idempotencyKey): RemoteResponse
    {
        $connection = self::connection($lead);

        if ($connection === null) {
            return new RemoteResponse(null, error: 'This organization has no enabled, complete website status connection.');
        }

        $url = (string) $connection->base_url;

        if (($problem = OutboundUrlGuard::problem($url)) !== null) {
            $result = new RemoteResponse(null, error: 'Blocked website URL: '.$problem);
            $this->logger->record(Integration::Website, 'status_push', 'POST', $url, null, 0, false, $result->error);

            return $result;
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $headers = [
            'Idempotency-Key' => $idempotencyKey,
            'X-FynnEdge-Event' => (string) ($payload['event'] ?? 'lead.status_changed'),
            ...RequestSigner::headers((string) $connection->credential('signing_secret'), 'POST', (string) parse_url($url, PHP_URL_PATH), $body),
        ];

        $started = hrtime(true);

        try {
            $response = Http::withToken((string) $connection->credential('api_key'))
                ->withHeaders($headers)
                ->withUserAgent('FynnHub/1.0')
                ->withoutRedirecting()
                ->acceptJson()
                ->timeout((int) $connection->setting('timeout', 10))
                ->connectTimeout(5)
                ->withBody($body, 'application/json')
                ->post($url);

            $json = $response->json();
            $result = new RemoteResponse(
                $response->status(),
                is_array($json) ? $json : null,
                $this->elapsed($started),
                $response->successful() ? null : 'Website answered '.$response->status().'.',
            );
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach the website: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::Website, 'status_push', 'POST', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
