<?php

namespace App\Services\Google;

use App\Enums\Integration;
use App\Models\GoogleConnection;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Calls Google's APIs (Analytics Data, Analytics Admin, Search Console,
 * Business Profile, Google Ads) as a connected Google account. Each call is logged
 * without its token; a refused token (401) is renewed on the next call.
 */
class GoogleApi
{
    public function __construct(
        private GoogleOAuth $oauth,
        private HttpCallLogger $logger,
    ) {}

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     *
     * @throws GoogleOAuthException when the account cannot be used for the scope
     */
    public function post(GoogleConnection $connection, string $scope, string $operation, string $url, array $body, array $headers = []): RemoteResponse
    {
        return $this->call($connection, $scope, $operation, 'POST', $url, $body, $headers);
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws GoogleOAuthException when the account cannot be used for the scope
     */
    public function put(GoogleConnection $connection, string $scope, string $operation, string $url, array $body): RemoteResponse
    {
        return $this->call($connection, $scope, $operation, 'PUT', $url, $body);
    }

    /**
     * @param  array<string, scalar>  $query
     *
     * @throws GoogleOAuthException when the account cannot be used for the scope
     */
    public function get(GoogleConnection $connection, string $scope, string $operation, string $url, array $query = []): RemoteResponse
    {
        return $this->call($connection, $scope, $operation, 'GET', $url, $query);
    }

    /**
     * Google's reason for a refusal: the message of its standard error body.
     */
    public static function reason(RemoteResponse $response): string
    {
        $message = $response->get('error.message');

        return Str::limit(is_string($message) && $message !== '' ? $message : (string) ($response->error ?? 'no reason given'), 300);
    }

    /**
     * Whether trying again later may work: no answer, too many requests or
     * a server error.
     */
    public static function isTemporary(RemoteResponse $response): bool
    {
        return $response->status === null || $response->status === 429 || $response->status >= 500;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     *
     * @throws GoogleOAuthException
     */
    private function call(GoogleConnection $connection, string $scope, string $operation, string $method, string $url, array $data, array $headers = []): RemoteResponse
    {
        $token = $this->oauth->accessToken($connection, $scope);
        $started = hrtime(true);

        try {
            $request = Http::withToken($token)->withHeaders($headers)->acceptJson()->timeout((int) config('fynnhub.google.timeout'))->connectTimeout(5)->withUserAgent('FynnHub/1.0');
            $response = match ($method) {
                'GET' => $request->get($url, $data),
                'PUT' => $request->put($url, $data),
                default => $request->post($url, $data),
            };
            $json = $response->json();

            $result = new RemoteResponse(
                $response->status(),
                is_array($json) ? $json : null,
                $this->elapsed($started),
                $response->successful() ? null : 'Google answered '.$response->status().'.',
            );
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach Google: '.Str::limit($exception->getMessage(), 300));
        }

        if ($result->status === 401) {
            $connection->forceFill(['access_token_expires_at' => null])->save();
        }

        $this->logger->record(Integration::Google, $operation, $method, $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
