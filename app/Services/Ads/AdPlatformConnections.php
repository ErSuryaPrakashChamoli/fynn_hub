<?php

namespace App\Services\Ads;

use App\Enums\AdPlatform;
use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Models\AdPlatformConnection;
use App\Models\User;
use App\Services\LinkedIn\LinkedInOAuth;
use App\Services\Microsoft\MicrosoftAdsOAuth;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Connecting, checking and disconnecting the ad platform users of the
 * current organization (LinkedIn members, Microsoft Advertising users).
 * Connecting the same user again updates its row, so the ad accounts
 * read through it carry on. Access that cannot be renewed raises a
 * warning some days before it runs out.
 */
class AdPlatformConnections
{
    /**
     * Days before access that cannot be renewed runs out that a warning
     * asks for the user to be connected again.
     */
    public const int ExpiryWarningDays = 7;

    public function __construct(private AlertManager $alerts) {}

    /**
     * The OAuth app FLI uses with the platform.
     */
    public function oauth(AdPlatform $platform): AdPlatformOAuth
    {
        return match ($platform) {
            AdPlatform::LinkedIn => app(LinkedInOAuth::class),
            AdPlatform::Microsoft => app(MicrosoftAdsOAuth::class),
            default => throw new InvalidArgumentException("FLI does not connect {$platform->getLabel()} users this way."),
        };
    }

    /**
     * Saves the user the platform signed in with the code from its
     * consent screen, under the name the member gave (already checked:
     * up to 100 characters).
     *
     * @throws AdPlatformException
     */
    public function complete(AdPlatform $platform, string $code, string $name, User $actor): AdPlatformConnection
    {
        $signedIn = $this->oauth($platform)->connect($code);
        $connection = AdPlatformConnection::query()->firstOrNew(['platform' => $platform, 'external_user' => $signedIn['external_user']]);

        $connection->forceFill([
            'name' => $name,
            'scopes' => $signedIn['scopes'],
            'access_token' => $signedIn['access_token'],
            'access_token_expires_at' => $signedIn['access_token_expires_at'],
            'refresh_token' => $signedIn['refresh_token'],
            'refresh_token_expires_at' => $signedIn['refresh_token_expires_at'],
            'is_active' => true,
            'checked_at' => now(),
            'last_error' => null,
            'connected_by_user_id' => $actor->getKey(),
        ])->save();

        $this->alerts->resolve($connection->invalidAlertKey(), 'The user was connected again.');
        $this->alerts->resolve($connection->expiringAlertKey(), 'The user was connected again.');

        return $connection;
    }

    /**
     * Asks the platform whether it still accepts the connection, as the
     * daily check does, and warns when its access is about to run out.
     * Null when it worked, otherwise what went wrong.
     */
    public function check(AdPlatformConnection $connection): ?string
    {
        try {
            $this->oauth($connection->platform)->verify($connection);
        } catch (AdPlatformException $exception) {
            if ($connection->is_active) {
                $connection->forceFill(['checked_at' => now(), 'last_error' => Str::limit($exception->getMessage(), 500, '')])->save();
            }

            return $exception->getMessage();
        }

        $connection->forceFill(['checked_at' => now(), 'last_error' => null])->save();
        $expiresAt = $connection->access_token_expires_at;

        if (blank($connection->refresh_token) && $expiresAt !== null && $expiresAt->isBefore(now()->addDays(self::ExpiryWarningDays))) {
            $this->alerts->raise(
                $connection->expiringAlertKey(),
                AlertSeverity::Warning,
                "{$connection->platform->getLabel()} access of {$connection->label()} runs out soon",
                "{$connection->platform->getLabel()} gives FLI access for a limited time. Connect {$connection->label()} again under Integrations → Ad platform accounts before ".$expiresAt->timezone(TenantContext::timezone())->format('j M Y').', or spend read through them stops.',
                Integration::tryFrom($connection->platform->value),
                ['ad_platform_connection_id' => $connection->getKey()],
            );
        } else {
            $this->alerts->resolve($connection->expiringAlertKey(), 'The access lasts long enough.');
        }

        return null;
    }

    /**
     * Drops the tokens. Ad accounts read through the user stop reading
     * spend until it is connected again. Neither LinkedIn nor Microsoft
     * offers a way for FLI to withdraw its own access; the user can remove
     * FLI in their account settings.
     */
    public function disconnect(AdPlatformConnection $connection): void
    {
        $connection->forceFill([
            'is_active' => false,
            'access_token' => null,
            'access_token_expires_at' => null,
            'refresh_token' => null,
            'refresh_token_expires_at' => null,
            'last_error' => null,
        ])->save();

        $this->alerts->resolve($connection->invalidAlertKey(), 'The user was disconnected.');
        $this->alerts->resolve($connection->expiringAlertKey(), 'The user was disconnected.');
    }
}
