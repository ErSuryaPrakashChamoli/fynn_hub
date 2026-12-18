<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\AdPlatform;
use Database\Factories\AdPlatformConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A LinkedIn member or Microsoft Advertising user a member connected
 * through FLI's OAuth app for that platform, to read the spend of the ad
 * accounts the user can see. Its tokens are encrypted and never shown;
 * `name` is what the member called it when connecting. A connection the
 * platform stopped accepting is switched off until it is connected again.
 */
#[Fillable(['organization_id', 'platform', 'external_user', 'name', 'scopes', 'access_token', 'access_token_expires_at', 'refresh_token', 'refresh_token_expires_at', 'is_active', 'checked_at', 'last_error', 'connected_by_user_id'])]
#[Hidden(['access_token', 'refresh_token'])]
class AdPlatformConnection extends Model
{
    /** @use HasFactory<AdPlatformConnectionFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * The platforms connected this way.
     *
     * @var list<AdPlatform>
     */
    public const array Platforms = [AdPlatform::LinkedIn, AdPlatform::Microsoft];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => AdPlatform::class,
            'scopes' => 'array',
            'access_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'refresh_token' => 'encrypted',
            'refresh_token_expires_at' => 'datetime',
            'is_active' => 'boolean',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by_user_id');
    }

    /**
     * Whether it can be used: on, holding an access token, for the platform.
     */
    public function isUsable(AdPlatform $platform): bool
    {
        return $this->is_active && $this->platform === $platform && filled($this->access_token);
    }

    /**
     * The connected users of the platform, as ID => name, for a form's
     * choice.
     *
     * @return array<int, string>
     */
    public static function optionsFor(AdPlatform $platform): array
    {
        return self::query()->where('platform', $platform)->where('is_active', true)->whereNotNull('access_token')->orderBy('name')->orderBy('id')->get()
            ->mapWithKeys(fn (self $connection): array => [$connection->getKey() => $connection->label()])
            ->all();
    }

    public function label(): string
    {
        return $this->name;
    }

    /**
     * The alert raised while the platform refuses its sign-in.
     */
    public function invalidAlertKey(): string
    {
        return 'ad_platform.token_invalid.'.$this->getKey();
    }

    /**
     * The alert raised while its access is about to run out.
     */
    public function expiringAlertKey(): string
    {
        return 'ad_platform.token_expiring.'.$this->getKey();
    }
}
