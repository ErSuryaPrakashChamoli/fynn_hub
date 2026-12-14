<?php

namespace App\Services\Website;

use App\Enums\Integration;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use App\Services\Security\RequestSigner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Pushes lead status updates to the website (decision D17). The website has
 * no endpoint for this yet (requirement W2), so the push is off by default.
 */
class WebsiteStatusClient
{
    public function __construct(private HttpCallLogger $logger) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function push(array $payload, string $idempotencyKey): RemoteResponse
    {
        $url = (string) config('fynnhub.website.status_push.url');

        if ($url === '' || blank(config('fynnhub.website.status_push.api_key')) || blank(config('fynnhub.website.status_push.signing_secret'))) {
            return new RemoteResponse(null, error: 'The website status push is not configured.');
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $headers = [
            'Idempotency-Key' => $idempotencyKey,
            'X-FynnEdge-Event' => (string) ($payload['event'] ?? 'lead.status_changed'),
            ...RequestSigner::headers((string) config('fynnhub.website.status_push.signing_secret'), 'POST', (string) parse_url($url, PHP_URL_PATH), $body),
        ];

        $started = hrtime(true);

        try {
            $response = Http::withToken((string) config('fynnhub.website.status_push.api_key'))
                ->withHeaders($headers)
                ->withUserAgent('FynnHub/1.0')
                ->acceptJson()
                ->timeout((int) config('fynnhub.website.status_push.timeout'))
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
