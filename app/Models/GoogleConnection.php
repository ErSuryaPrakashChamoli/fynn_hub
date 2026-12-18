<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\GoogleConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Google account a member connected through FLI's OAuth client. Its
 * refresh token (and the short-lived access token from it) is encrypted
 * and never shown; `scopes` lists what Google granted. A connection that
 * Google stopped accepting is switched off until it is connected again.
 */
#[Fillable(['organization_id', 'google_subject', 'google_email', 'scopes', 'refresh_token', 'access_token', 'access_token_expires_at', 'is_active', 'checked_at', 'last_error', 'connected_by_user_id'])]
#[Hidden(['refresh_token', 'access_token'])]
class GoogleConnection extends Model
{
    /** @use HasFactory<GoogleConnectionFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    public const string DataManagerScope = 'https://www.googleapis.com/auth/datamanager';

    public const string AnalyticsScope = 'https://www.googleapis.com/auth/analytics.readonly';

    public const string SearchConsoleScope = 'https://www.googleapis.com/auth/webmasters.readonly';

    public const string BusinessProfileScope = 'https://www.googleapis.com/auth/business.manage';

    public const string AdsScope = 'https://www.googleapis.com/auth/adwords';

    /**
     * The Google access FLI uses, by scope, as members know it.
     *
     * @var array<string, string>
     */
    public const array Uses = [
        self::DataManagerScope => 'Google Ads conversions',
        self::AnalyticsScope => 'Google Analytics',
        self::SearchConsoleScope => 'Search Console',
        self::BusinessProfileScope => 'Google Business Profile',
        self::AdsScope => 'Google Ads spend',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'google_email' => 'encrypted',
            'scopes' => 'array',
            'refresh_token' => 'encrypted',
            'access_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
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

    public function hasScope(string $scope): bool
    {
        return in_array($scope, (array) $this->scopes, true);
    }

    /**
     * Whether it can be used: on, with a refresh token, and with the given
     * access (or, without one, access to anything FLI uses).
     */
    public function isUsable(?string $scope = null): bool
    {
        return $this->is_active && filled($this->refresh_token) && ($scope === null ? $this->uses() !== [] : $this->hasScope($scope));
    }

    /**
     * What FLI may use the account for, as members know it.
     *
     * @return list<string>
     */
    public function uses(): array
    {
        return array_values(array_filter(self::Uses, fn (string $scope): bool => $this->hasScope($scope), ARRAY_FILTER_USE_KEY));
    }

    /**
     * The connected accounts with the given access, as ID => email, for a
     * form's choice.
     *
     * @return array<int, string>
     */
    public static function optionsFor(string $scope): array
    {
        return self::query()->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (self $connection): bool => $connection->isUsable($scope))
            ->mapWithKeys(fn (self $connection): array => [$connection->getKey() => $connection->label()])
            ->all();
    }

    public function label(): string
    {
        return (string) $this->google_email;
    }
}
