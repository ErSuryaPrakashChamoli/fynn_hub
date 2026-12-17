<?php

namespace App\Services\Google;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Models\GoogleConnection;
use App\Services\Monitoring\AlertManager;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * FLI's OAuth client with Google: the consent screen address, the code
 * exchange, and access tokens refreshed from a connection's refresh token.
 * When Google stops accepting a refresh token (`invalid_grant`: revoked,
 * password changed, or expired because the app is still in testing) the
 * connection is switched off and a critical alert asks for it to be
 * connected again.
 */
class GoogleOAuth
{
    /**
     * Seconds before expiry at which an access token is refreshed.
     */
    private const int RefreshMargin = 60;

    public function __construct(
        private HttpCallLogger $logger,
        private AlertManager $alerts,
    ) {}

    public function isConfigured(): bool
    {
        return filled(config('fynnhub.google.client_id')) && filled(config('fynnhub.google.client_secret'));
    }

    public function redirectUri(): string
    {
        return route('google.callback');
    }

    /**
     * Google's consent screen, asking for lasting (offline) access.
     */
    public function authorizationUrl(string $state): string
    {
        return config('fynnhub.google.auth_url').'?'.http_build_query([
            'client_id' => (string) config('fynnhub.google.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', (array) config('fynnhub.google.scopes')),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Trades the code from the consent screen for tokens.
     *
     * @return array<string, mixed> Google's token answer
     *
     * @throws GoogleOAuthException
     */
    public function exchange(string $code): array
    {
        $response = $this->post('oauth_token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);

        if (! $response->successful() || ! is_string($response->get('access_token'))) {
            throw new GoogleOAuthException('Google did not connect the account: '.$this->reason($response), $this->isTemporary($response));
        }

        return (array) $response->json;
    }

    /**
     * A valid access token for the connection, refreshed when it has run
     * out or is about to. With a scope, the account must have given FLI
     * that access; without one, any access FLI uses.
     *
     * @throws GoogleOAuthException
     */
    public function accessToken(GoogleConnection $connection, ?string $scope = null): string
    {
        if (! $connection->is_active || blank($connection->refresh_token)) {
            throw new GoogleOAuthException('The Google account '.$connection->label().' is disconnected. Connect it again under Integrations → Google accounts.');
        }

        if ($scope === null ? $connection->uses() === [] : ! $connection->hasScope($scope)) {
            throw new GoogleOAuthException($scope === null
                ? 'The Google account '.$connection->label().' has not given FLI access to anything it uses. Connect it again under Integrations → Google accounts and leave the boxes ticked.'
                : 'The Google account '.$connection->label().' has not given FLI access to '.(GoogleConnection::Uses[$scope] ?? $scope).'. Connect it again under Integrations → Google accounts and leave that box ticked.');
        }

        $expiresAt = $connection->access_token_expires_at;

        if (filled($connection->access_token) && $expiresAt !== null && $expiresAt->isAfter(now()->addSeconds(self::RefreshMargin))) {
            return (string) $connection->access_token;
        }

        $response = $this->post('oauth_refresh', [
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $connection->refresh_token,
        ]);
        $token = $response->get('access_token');

        if ($response->successful() && is_string($token) && $token !== '') {
            $connection->forceFill([
                'access_token' => $token,
                'access_token_expires_at' => now()->addSeconds(max(0, (int) $response->get('expires_in', 3600))),
                'checked_at' => now(),
                'last_error' => null,
            ])->save();

            return $token;
        }

        if ($response->get('error') === 'invalid_grant') {
            $this->switchOff($connection, $this->reason($response));

            throw new GoogleOAuthException('Google no longer accepts the sign-in of '.$connection->label().'. Connect it again under Integrations → Google accounts.');
        }

        throw new GoogleOAuthException('Google could not renew access for '.$connection->label().': '.$this->reason($response), $this->isTemporary($response));
    }

    /**
     * Asks Google to forget FLI's access. False when Google could not be
     * asked; the token is dropped by FLI either way.
     */
    public function revoke(GoogleConnection $connection): bool
    {
        $token = $connection->refresh_token ?? $connection->access_token;

        if (blank($token)) {
            return true;
        }

        $url = (string) config('fynnhub.google.revoke_url');
        $started = hrtime(true);

        try {
            $response = Http::asForm()->timeout((int) config('fynnhub.google.timeout'))->connectTimeout(5)->post($url, ['token' => $token]);
            $status = $response->status();
            $successful = $response->successful() || $response->json('error') === 'invalid_token';
        } catch (ConnectionException) {
            $status = null;
            $successful = false;
        }

        $this->logger->record(Integration::Google, 'oauth_revoke', 'POST', $url, $status, $this->elapsed($started), $successful, $successful ? null : 'Google did not confirm the revocation.');

        return $successful;
    }

    private function switchOff(GoogleConnection $connection, string $reason): void
    {
        $connection->forceFill([
            'is_active' => false,
            'refresh_token' => null,
            'access_token' => null,
            'access_token_expires_at' => null,
            'checked_at' => now(),
            'last_error' => Str::limit('Google no longer accepts this sign-in ('.$reason.'). Connect the account again.', 500, ''),
        ])->save();

        $this->alerts->raise(
            'google.token_invalid.'.$connection->getKey(),
            AlertSeverity::Critical,
            'Google no longer accepts a connected account',
            $connection->label().' must be connected again under Integrations → Google accounts; Google Ads conversions through it are not sent until then.',
            Integration::Google,
            ['google_connection' => $connection->getKey()],
        );
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function post(string $operation, array $fields): RemoteResponse
    {
        $url = (string) config('fynnhub.google.token_url');
        $started = hrtime(true);

        try {
            $response = Http::asForm()->acceptJson()->timeout((int) config('fynnhub.google.timeout'))->connectTimeout(5)
                ->post($url, $fields + [
                    'client_id' => (string) config('fynnhub.google.client_id'),
                    'client_secret' => (string) config('fynnhub.google.client_secret'),
                ]);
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

        $this->logger->record(Integration::Google, $operation, 'POST', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    private function reason(RemoteResponse $response): string
    {
        $error = $response->get('error');
        $description = $response->get('error_description');

        return match (true) {
            is_string($error) && is_string($description) => $error.': '.Str::limit($description, 200),
            is_string($error) => $error,
            default => (string) ($response->error ?? 'no reason given'),
        };
    }

    private function isTemporary(RemoteResponse $response): bool
    {
        return $response->status === null || $response->status === 429 || $response->status >= 500;
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
