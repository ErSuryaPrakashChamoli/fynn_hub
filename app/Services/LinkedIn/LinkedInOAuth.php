<?php

namespace App\Services\LinkedIn;

use App\Enums\AdPlatform;
use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Models\AdPlatformConnection;
use App\Services\Ads\AdPlatformException;
use App\Services\Ads\AdPlatformOAuth;
use App\Services\Monitoring\AlertManager;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * FLI's LinkedIn app: the consent screen, the code exchange, and the
 * member's 60-day access token. LinkedIn gives refresh tokens only to its
 * marketing partners; without one, a token that has run out or that
 * LinkedIn refuses switches the connection off with a critical alert, and
 * the member connects again.
 */
class LinkedInOAuth implements AdPlatformOAuth
{
    /**
     * Seconds before expiry at which an access token counts as run out.
     */
    private const int RefreshMargin = 60;

    /**
     * LinkedIn's documented lifespan of an access token, used when its
     * answer leaves `expires_in` out.
     */
    private const int TokenLifetimeSeconds = 5_184_000;

    public function __construct(
        private HttpCallLogger $logger,
        private AlertManager $alerts,
    ) {}

    public function platform(): AdPlatform
    {
        return AdPlatform::LinkedIn;
    }

    public function isConfigured(): bool
    {
        return filled(config('fynnhub.linkedin_ads.client_id')) && filled(config('fynnhub.linkedin_ads.client_secret'));
    }

    public function redirectUri(): string
    {
        return route('ad-platforms.callback', ['platform' => AdPlatform::LinkedIn->value]);
    }

    public function authorizationUrl(string $state): string
    {
        return config('fynnhub.linkedin_ads.auth_url').'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => (string) config('fynnhub.linkedin_ads.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'state' => $state,
            'scope' => implode(' ', (array) config('fynnhub.linkedin_ads.scopes')),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $code): array
    {
        $response = $this->tokenRequest('linkedin_oauth_token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);
        $token = $response->get('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new AdPlatformException('LinkedIn did not connect the member: '.$this->reason($response), self::isTemporary($response));
        }

        $scopes = array_values(array_filter(preg_split('/[\s,]+/', (string) $response->get('scope', '')) ?: []));
        $missing = array_values(array_diff((array) config('fynnhub.linkedin_ads.scopes'), $scopes));

        if ($missing !== []) {
            throw new AdPlatformException('LinkedIn did not give FLI '.implode(' and ', $missing).'. FLI\'s LinkedIn app needs the Advertising API product; connect again and allow access.');
        }

        $refreshToken = $response->get('refresh_token');
        $refreshable = is_string($refreshToken) && $refreshToken !== '';

        return [
            'external_user' => $this->member($token),
            'scopes' => $scopes,
            'access_token' => $token,
            'access_token_expires_at' => CarbonImmutable::now()->addSeconds($this->lifetime($response)),
            'refresh_token' => $refreshable ? $refreshToken : null,
            'refresh_token_expires_at' => $refreshable && is_numeric($response->get('refresh_token_expires_in')) ? CarbonImmutable::now()->addSeconds((int) $response->get('refresh_token_expires_in')) : null,
        ];
    }

    public function accessToken(AdPlatformConnection $connection): string
    {
        if (! $connection->is_active || blank($connection->access_token)) {
            throw new AdPlatformException('The LinkedIn member '.$connection->label().' is disconnected. Connect them again under Integrations → Ad platform accounts.');
        }

        $expiresAt = $connection->access_token_expires_at;

        if ($expiresAt !== null && $expiresAt->isAfter(now()->addSeconds(self::RefreshMargin))) {
            return (string) $connection->access_token;
        }

        $refreshExpiresAt = $connection->refresh_token_expires_at;

        if (blank($connection->refresh_token) || ($refreshExpiresAt !== null && $refreshExpiresAt->isPast())) {
            $this->switchOff($connection, $expiresAt === null ? 'LinkedIn refused its access token' : 'its access ran out on '.$expiresAt->toDateString());

            throw new AdPlatformException('LinkedIn no longer accepts the sign-in of '.$connection->label().'. Connect them again under Integrations → Ad platform accounts.');
        }

        $response = $this->tokenRequest('linkedin_oauth_refresh', [
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $connection->refresh_token,
        ]);
        $token = $response->get('access_token');

        if ($response->successful() && is_string($token) && $token !== '') {
            $refreshToken = $response->get('refresh_token');

            $connection->forceFill([
                'access_token' => $token,
                'access_token_expires_at' => now()->addSeconds($this->lifetime($response)),
                'refresh_token' => is_string($refreshToken) && $refreshToken !== '' ? $refreshToken : $connection->refresh_token,
                'checked_at' => now(),
                'last_error' => null,
            ])->save();

            return $token;
        }

        if (in_array($response->status, [400, 401], true)) {
            $this->switchOff($connection, $this->reason($response));

            throw new AdPlatformException('LinkedIn no longer accepts the sign-in of '.$connection->label().'. Connect them again under Integrations → Ad platform accounts.');
        }

        throw new AdPlatformException('LinkedIn could not renew access for '.$connection->label().': '.$this->reason($response), self::isTemporary($response));
    }

    public function verify(AdPlatformConnection $connection): void
    {
        $this->member($this->accessToken($connection), $connection);
    }

    /**
     * The headers every call to LinkedIn's versioned API carries.
     *
     * @return array<string, string>
     */
    public static function headers(): array
    {
        return [
            'Linkedin-Version' => (string) config('fynnhub.linkedin_ads.version'),
            'X-Restli-Protocol-Version' => '2.0.0',
        ];
    }

    /**
     * Whether trying again later may work: no answer, throttling or a
     * server error.
     */
    public static function isTemporary(RemoteResponse $response): bool
    {
        return $response->status === null || $response->status === 429 || $response->status >= 500;
    }

    /**
     * The member who signed in, from their roles on ad accounts (which the
     * `r_ads` access covers, so FLI needs no profile access). A member
     * with no role on any ad account cannot be used to read spend.
     *
     * @throws AdPlatformException
     */
    private function member(string $token, ?AdPlatformConnection $connection = null): string
    {
        $url = LinkedInApi::url('adAccountUsers?q=authenticatedUser');
        $started = hrtime(true);

        try {
            $response = Http::withToken($token)->withHeaders(self::headers())->acceptJson()->timeout((int) config('fynnhub.linkedin_ads.timeout'))->connectTimeout(5)->get($url);
            $json = $response->json();
            $result = new RemoteResponse($response->status(), is_array($json) ? $json : null, $this->elapsed($started), $response->successful() ? null : 'LinkedIn answered '.$response->status().'.');
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach LinkedIn: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::LinkedIn, 'linkedin_member', 'GET', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        if ($result->status === 401 && $connection instanceof AdPlatformConnection) {
            $this->switchOff($connection, $this->reason($result));

            throw new AdPlatformException('LinkedIn no longer accepts the sign-in of '.$connection->label().'. Connect them again under Integrations → Ad platform accounts.');
        }

        if (! $result->successful()) {
            throw new AdPlatformException('LinkedIn did not say which member signed in: '.$this->reason($result), self::isTemporary($result));
        }

        $user = $result->get('elements.0.user');

        if ((array) $result->get('elements', []) === []) {
            throw new AdPlatformException('The LinkedIn member has no role on any ad account. Give them a role (Viewer is enough) in Campaign Manager, then connect again.');
        }

        if (! is_string($user) || preg_match('/^urn:li:person:[A-Za-z0-9_-]{1,64}$/', $user) !== 1) {
            throw new AdPlatformException('LinkedIn did not say which member signed in. Connect again.');
        }

        return $user;
    }

    private function switchOff(AdPlatformConnection $connection, string $reason): void
    {
        $connection->forceFill([
            'is_active' => false,
            'access_token' => null,
            'access_token_expires_at' => null,
            'refresh_token' => null,
            'refresh_token_expires_at' => null,
            'checked_at' => now(),
            'last_error' => Str::limit('LinkedIn no longer accepts this sign-in ('.$reason.'). Connect the member again.', 500, ''),
        ])->save();

        $this->alerts->resolve($connection->expiringAlertKey(), 'The LinkedIn access was switched off.');
        $this->alerts->raise(
            $connection->invalidAlertKey(),
            AlertSeverity::Critical,
            'LinkedIn no longer accepts a connected member',
            $connection->label().' must be connected again under Integrations → Ad platform accounts; LinkedIn spend read through them stops until then.',
            Integration::LinkedIn,
            ['ad_platform_connection_id' => $connection->getKey()],
        );
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function tokenRequest(string $operation, array $fields): RemoteResponse
    {
        $url = (string) config('fynnhub.linkedin_ads.token_url');
        $started = hrtime(true);

        try {
            $response = Http::asForm()->acceptJson()->timeout((int) config('fynnhub.linkedin_ads.timeout'))->connectTimeout(5)
                ->post($url, $fields + [
                    'client_id' => (string) config('fynnhub.linkedin_ads.client_id'),
                    'client_secret' => (string) config('fynnhub.linkedin_ads.client_secret'),
                ]);
            $json = $response->json();
            $result = new RemoteResponse($response->status(), is_array($json) ? $json : null, $this->elapsed($started), $response->successful() ? null : 'LinkedIn answered '.$response->status().'.');
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach LinkedIn: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::LinkedIn, $operation, 'POST', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    /**
     * LinkedIn's reason: an OAuth error and its description, or an API
     * error's message.
     */
    private function reason(RemoteResponse $response): string
    {
        $error = $response->get('error');
        $description = $response->get('error_description');
        $message = $response->get('message');

        return match (true) {
            is_string($error) && is_string($description) => $error.': '.Str::limit($description, 200),
            is_string($error) => $error,
            is_string($message) && $message !== '' => Str::limit($message, 200),
            default => (string) ($response->error ?? 'no reason given'),
        };
    }

    /**
     * Seconds the new access token lasts: LinkedIn's `expires_in`, or its
     * documented lifespan when the answer gives no number.
     */
    private function lifetime(RemoteResponse $response): int
    {
        $expiresIn = $response->get('expires_in');

        return is_numeric($expiresIn) ? max(0, (int) $expiresIn) : self::TokenLifetimeSeconds;
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
