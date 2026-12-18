<?php

namespace App\Services\Google;

use App\Models\GoogleConnection;
use App\Models\User;
use App\Services\Monitoring\AlertManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Connecting, checking and disconnecting the Google accounts of the
 * current organization. Connecting the same Google account again updates
 * its row, so the destinations that use it carry on.
 */
class GoogleConnections
{
    public function __construct(
        private GoogleOAuth $oauth,
        private AlertManager $alerts,
    ) {}

    /**
     * Saves the account Google signed in with the code from its consent
     * screen.
     *
     * @throws GoogleOAuthException
     */
    public function complete(string $code, User $actor): GoogleConnection
    {
        $tokens = $this->oauth->exchange($code);
        $scopes = array_values(array_filter(explode(' ', (string) ($tokens['scope'] ?? ''))));

        if (array_intersect(array_keys(GoogleConnection::Uses), $scopes) === []) {
            throw new GoogleOAuthException('Google did not give FLI access to anything it uses ('.Arr::join(array_values(GoogleConnection::Uses), ', ', ' or ').'). Connect again and leave the boxes ticked on Google\'s consent screen.');
        }

        $identity = $this->identity((string) ($tokens['id_token'] ?? ''));

        if ($identity === null) {
            throw new GoogleOAuthException('Google did not say which account was signed in. Connect again.');
        }

        $connection = GoogleConnection::query()->firstOrNew(['google_subject' => $identity['sub']]);
        $refreshToken = is_string($tokens['refresh_token'] ?? null) && $tokens['refresh_token'] !== '' ? $tokens['refresh_token'] : $connection->refresh_token;

        if (blank($refreshToken)) {
            throw new GoogleOAuthException('Google did not give FLI lasting access to the account. Remove FLI under the account\'s third-party access at myaccount.google.com, then connect again.');
        }

        $connection->forceFill([
            'google_email' => $identity['email'],
            'scopes' => $scopes,
            'refresh_token' => $refreshToken,
            'access_token' => (string) $tokens['access_token'],
            'access_token_expires_at' => now()->addSeconds(max(0, (int) ($tokens['expires_in'] ?? 3600))),
            'is_active' => true,
            'checked_at' => now(),
            'last_error' => null,
            'connected_by_user_id' => $actor->getKey(),
        ])->save();

        $this->alerts->resolve('google.token_invalid.'.$connection->getKey(), 'The Google account was connected again.');

        return $connection;
    }

    /**
     * Renews the access token now, as the daily check does. Null when it
     * worked, otherwise what went wrong.
     */
    public function check(GoogleConnection $connection): ?string
    {
        $connection->forceFill(['access_token_expires_at' => null])->save();

        try {
            $this->oauth->accessToken($connection);

            return null;
        } catch (GoogleOAuthException $exception) {
            if ($connection->is_active) {
                $connection->forceFill(['checked_at' => now(), 'last_error' => Str::limit($exception->getMessage(), 500, '')])->save();
            }

            return $exception->getMessage();
        }
    }

    /**
     * Asks Google to forget FLI's access and drops the tokens. Destinations
     * using the account stop reporting until it is connected again.
     *
     * @return bool whether Google confirmed
     */
    public function disconnect(GoogleConnection $connection): bool
    {
        $revoked = $this->oauth->revoke($connection);

        $connection->forceFill([
            'is_active' => false,
            'refresh_token' => null,
            'access_token' => null,
            'access_token_expires_at' => null,
            'last_error' => null,
        ])->save();

        $this->alerts->resolve('google.token_invalid.'.$connection->getKey(), 'The Google account was disconnected.');

        return $revoked;
    }

    /**
     * The account in the ID token Google returned with the tokens. The
     * token came straight from Google's token endpoint over TLS, so its
     * signature is not checked again.
     *
     * @return array{sub: string, email: string}|null
     */
    private function identity(string $idToken): ?array
    {
        $parts = explode('.', $idToken);

        if (count($parts) !== 3) {
            return null;
        }

        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        $subject = is_array($claims) ? ($claims['sub'] ?? null) : null;

        if (! is_string($subject) || preg_match('/^\d{1,64}$/', $subject) !== 1) {
            return null;
        }

        return ['sub' => $subject, 'email' => Str::limit(is_string($claims['email'] ?? null) ? $claims['email'] : 'Google account '.$subject, 191, '')];
    }
}
