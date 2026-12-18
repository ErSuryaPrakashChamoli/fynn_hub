<?php

namespace App\Services\Microsoft;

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
 * FLI's Microsoft Entra app for Microsoft Advertising: the consent screen,
 * the code exchange and the user's access. Access tokens last about an
 * hour and are renewed with the refresh token, which Microsoft replaces
 * at each renewal, so the newest one is always kept. A refresh token
 * Microsoft refuses switches the connection off with a critical alert,
 * and the user connects again; a refusal of FLI's own app (such as a
 * client secret that ran out) keeps the user's tokens.
 */
class MicrosoftAdsOAuth implements AdPlatformOAuth
{
    /**
     * OAuth errors meaning Microsoft refuses the user's refresh token
     * (revoked, run out, or the user must sign in again). Other refusals,
     * such as a client secret that ran out, are FLI's to fix and keep the
     * user's tokens.
     */
    private const array RefusedGrantErrors = ['invalid_grant', 'interaction_required'];

    /**
     * Seconds before expiry at which an access token counts as run out.
     */
    private const int RefreshMargin = 60;

    /**
     * An access token's lifespan when Microsoft's answer gives no number.
     */
    private const int TokenLifetimeSeconds = 3_600;

    public function __construct(
        private HttpCallLogger $logger,
        private AlertManager $alerts,
    ) {}

    public function platform(): AdPlatform
    {
        return AdPlatform::Microsoft;
    }

    public function isConfigured(): bool
    {
        return filled(config('fynnhub.microsoft_ads.client_id'))
            && filled(config('fynnhub.microsoft_ads.client_secret'))
            && filled(config('fynnhub.microsoft_ads.developer_token'));
    }

    public function redirectUri(): string
    {
        return route('ad-platforms.callback', ['platform' => AdPlatform::Microsoft->value]);
    }

    public function authorizationUrl(string $state): string
    {
        return config('fynnhub.microsoft_ads.auth_url').'?'.http_build_query([
            'client_id' => (string) config('fynnhub.microsoft_ads.client_id'),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(),
            'response_mode' => 'query',
            'scope' => self::scope(),
            'state' => $state,
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $code): array
    {
        $response = $this->tokenRequest('microsoft_oauth_token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);
        $token = $response->get('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new AdPlatformException('Microsoft did not connect the user: '.$this->reason($response), self::isTemporary($response));
        }

        $scopes = array_values(array_filter(preg_split('/\s+/', (string) $response->get('scope', '')) ?: []));

        if (! in_array(self::adsScope(), $scopes, true)) {
            throw new AdPlatformException('Microsoft did not give FLI access to Microsoft Advertising. Connect again and accept the access FLI asks for.');
        }

        $refreshToken = $response->get('refresh_token');

        if (! is_string($refreshToken) || $refreshToken === '') {
            throw new AdPlatformException('Microsoft did not give FLI lasting access to the user. Connect again and accept the access FLI asks for.');
        }

        return [
            'external_user' => $this->user($token),
            'scopes' => $scopes,
            'access_token' => $token,
            'access_token_expires_at' => CarbonImmutable::now()->addSeconds($this->lifetime($response)),
            'refresh_token' => $refreshToken,
            'refresh_token_expires_at' => null,
        ];
    }

    public function accessToken(AdPlatformConnection $connection): string
    {
        if (! $connection->is_active || blank($connection->access_token)) {
            throw new AdPlatformException('The Microsoft Advertising user '.$connection->label().' is disconnected. Connect them again under Integrations → Ad platform accounts.');
        }

        $expiresAt = $connection->access_token_expires_at;

        if ($expiresAt !== null && $expiresAt->isAfter(now()->addSeconds(self::RefreshMargin))) {
            return (string) $connection->access_token;
        }

        if (blank($connection->refresh_token)) {
            $this->switchOff($connection, 'no refresh token');

            throw new AdPlatformException('Microsoft no longer accepts the sign-in of '.$connection->label().'. Connect them again under Integrations → Ad platform accounts.');
        }

        $response = $this->tokenRequest('microsoft_oauth_refresh', [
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

        if (in_array($response->get('error'), self::RefusedGrantErrors, true)) {
            $this->switchOff($connection, $this->reason($response));

            throw new AdPlatformException('Microsoft no longer accepts the sign-in of '.$connection->label().'. Connect them again under Integrations → Ad platform accounts.');
        }

        throw new AdPlatformException('Microsoft could not renew access for '.$connection->label().': '.$this->reason($response), self::isTemporary($response));
    }

    public function verify(AdPlatformConnection $connection): void
    {
        $this->user($this->accessToken($connection));
    }

    /**
     * The scopes FLI asks for, as one space-separated string.
     */
    public static function scope(): string
    {
        return 'openid offline_access '.self::adsScope();
    }

    /**
     * The scope that lets FLI call Microsoft Advertising for the user:
     * production's, or the sandbox's when FLI is set up for the sandbox.
     */
    public static function adsScope(): string
    {
        return (string) config('fynnhub.microsoft_ads.ads_scope');
    }

    /**
     * Whether trying again later may work: no answer, throttling, a server
     * error, or Microsoft Advertising's own "too many calls" and internal
     * error codes.
     */
    public static function isTemporary(RemoteResponse $response): bool
    {
        return $response->status === null || $response->status === 429 || $response->status >= 500
            || in_array(MicrosoftAdsApi::fault($response)['code'], [0, 117, 207], true);
    }

    /**
     * The Microsoft Advertising user who signed in, by their user ID.
     *
     * @throws AdPlatformException
     */
    private function user(string $token): string
    {
        $result = MicrosoftAdsApi::send($this->logger, $token, 'microsoft_user', MicrosoftAdsApi::url('customer_url', 'User/Query'), ['UserId' => null]);

        if (! $result->successful()) {
            throw new AdPlatformException('Microsoft Advertising did not say which user signed in: '.MicrosoftAdsApi::describe($result), self::isTemporary($result));
        }

        $userId = $result->get('User.Id');

        if ((! is_string($userId) && ! is_int($userId)) || preg_match('/^\d{1,19}$/', (string) $userId) !== 1) {
            throw new AdPlatformException('Microsoft Advertising did not say which user signed in. The Microsoft account must be a Microsoft Advertising user; connect again.');
        }

        return (string) $userId;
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
            'last_error' => Str::limit('Microsoft no longer accepts this sign-in ('.$reason.'). Connect the user again.', 500, ''),
        ])->save();

        $this->alerts->raise(
            $connection->invalidAlertKey(),
            AlertSeverity::Critical,
            'Microsoft no longer accepts a connected Microsoft Advertising user',
            $connection->label().' must be connected again under Integrations → Ad platform accounts; Microsoft Advertising spend read through them stops until then.',
            Integration::Microsoft,
            ['ad_platform_connection_id' => $connection->getKey()],
        );
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function tokenRequest(string $operation, array $fields): RemoteResponse
    {
        $url = (string) config('fynnhub.microsoft_ads.token_url');
        $started = hrtime(true);

        try {
            $response = Http::asForm()->acceptJson()->timeout((int) config('fynnhub.microsoft_ads.timeout'))->connectTimeout(5)
                ->post($url, $fields + [
                    'client_id' => (string) config('fynnhub.microsoft_ads.client_id'),
                    'client_secret' => (string) config('fynnhub.microsoft_ads.client_secret'),
                    'scope' => self::scope(),
                ]);
            $json = $response->json();
            $result = new RemoteResponse($response->status(), is_array($json) ? $json : null, MicrosoftAdsApi::elapsed($started), $response->successful() ? null : 'Microsoft answered '.$response->status().'.');
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, MicrosoftAdsApi::elapsed($started), 'Could not reach Microsoft: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::Microsoft, $operation, 'POST', $url, $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    /**
     * Microsoft's reason: the OAuth error and the first line of its
     * description (the rest is trace and correlation IDs).
     */
    private function reason(RemoteResponse $response): string
    {
        $error = $response->get('error');
        $description = $response->get('error_description');

        return match (true) {
            is_string($error) && is_string($description) => $error.': '.Str::limit(trim(strtok($description, "\r\n") ?: ''), 200),
            is_string($error) => $error,
            default => (string) ($response->error ?? 'no reason given'),
        };
    }

    /**
     * Seconds the new access token lasts: Microsoft's `expires_in`, or an
     * hour when the answer gives no number.
     */
    private function lifetime(RemoteResponse $response): int
    {
        $expiresIn = $response->get('expires_in');

        return is_numeric($expiresIn) ? max(0, (int) $expiresIn) : self::TokenLifetimeSeconds;
    }
}
