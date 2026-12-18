<?php

namespace App\Services\LinkedIn;

use App\Enums\Integration;
use App\Models\AdPlatformConnection;
use App\Services\Ads\AdPlatformException;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reads LinkedIn's versioned Marketing API (`/rest`) as a connected
 * member. Addresses are passed whole, because Rest.li's query syntax
 * (`List(...)`, `(start:(...))`) must reach LinkedIn as written. Each call
 * is logged without its token; a token LinkedIn refuses (401) counts as
 * run out, so the next call renews it or switches the connection off.
 */
class LinkedInApi
{
    public function __construct(
        private LinkedInOAuth $oauth,
        private HttpCallLogger $logger,
    ) {}

    /**
     * @throws AdPlatformException when the member's access cannot be used
     */
    public function get(AdPlatformConnection $connection, string $operation, string $url): RemoteResponse
    {
        $token = $this->oauth->accessToken($connection);
        $started = hrtime(true);

        try {
            $response = Http::withToken($token)->withHeaders(LinkedInOAuth::headers())->acceptJson()
                ->timeout((int) config('fynnhub.linkedin_ads.timeout'))->connectTimeout(5)->withUserAgent('FynnHub/1.0')
                ->get($url);
            $json = $response->json();
            $result = new RemoteResponse($response->status(), is_array($json) ? $json : null, $this->elapsed($started), $response->successful() ? null : 'LinkedIn answered '.$response->status().'.');
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach LinkedIn: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::LinkedIn, $operation, 'GET', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        if ($result->status === 401) {
            $connection->forceFill(['access_token_expires_at' => null])->save();
        }

        return $result;
    }

    /**
     * The versioned API's address of a path, such as `adAccounts/123`.
     */
    public static function url(string $path): string
    {
        return rtrim((string) config('fynnhub.linkedin_ads.api_url'), '/').'/'.ltrim($path, '/');
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
