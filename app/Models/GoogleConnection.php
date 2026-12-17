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
     * Whether it can be used to send: on, with a refresh token and access
     * to the Data Manager API.
     */
    public function isUsable(): bool
    {
        return $this->is_active && filled($this->refresh_token) && $this->hasScope(self::DataManagerScope);
    }

    public function label(): string
    {
        return (string) $this->google_email;
    }
}
