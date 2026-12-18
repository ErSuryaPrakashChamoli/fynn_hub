<?php

namespace App\Services\Ads;

use App\Enums\AdPlatform;
use App\Models\AdPlatformConnection;
use Carbon\CarbonImmutable;

/**
 * FLI's OAuth app with an ad platform that has no connection of its own
 * in FLI (LinkedIn): its consent screen, the code exchange with the user's
 * identity, and access tokens kept usable.
 */
interface AdPlatformOAuth
{
    public function platform(): AdPlatform;

    public function isConfigured(): bool;

    public function authorizationUrl(string $state): string;

    /**
     * Trades the code from the consent screen for tokens and finds out who
     * signed in.
     *
     * @return array{external_user: string, scopes: list<string>, access_token: string, access_token_expires_at: CarbonImmutable, refresh_token: ?string, refresh_token_expires_at: ?CarbonImmutable}
     *
     * @throws AdPlatformException
     */
    public function connect(string $code): array;

    /**
     * A valid access token for the connection, renewed when it has run out
     * and can be. A connection that cannot be used any more is switched off
     * with a critical alert.
     *
     * @throws AdPlatformException
     */
    public function accessToken(AdPlatformConnection $connection): string;

    /**
     * Asks the platform who the connection signs in as, which also proves
     * the token is still accepted.
     *
     * @throws AdPlatformException
     */
    public function verify(AdPlatformConnection $connection): void;
}
