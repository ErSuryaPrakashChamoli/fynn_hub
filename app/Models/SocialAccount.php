<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use Database\Factories\SocialAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A client's social profile that content is published to. Automatic
 * publishing through Meta uses the connected Page's token, and to a Google
 * Business Profile location the connected Google account; nothing secret
 * is stored here.
 *
 * `capabilities`: the latest capability profile (see SocialCapabilities).
 */
#[Fillable([
    'organization_id', 'workspace_id', 'platform', 'name', 'handle', 'external_id', 'publisher', 'meta_page_id', 'google_connection_id',
    'status', 'capabilities', 'scopes', 'token_expires_at', 'last_checked_at', 'last_error', 'daily_limit', 'created_by_user_id',
])]
class SocialAccount extends Model
{
    /** @use HasFactory<SocialAccountFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => SocialPlatform::class,
            'publisher' => PublisherKind::class,
            'status' => SocialAccountStatus::class,
            'capabilities' => 'array',
            'scopes' => 'array',
            'token_expires_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'daily_limit' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<MetaPage, $this>
     */
    public function metaPage(): BelongsTo
    {
        return $this->belongsTo(MetaPage::class);
    }

    /**
     * The Google account a Google Business Profile location is posted to
     * as; the location is `external_id`.
     *
     * @return BelongsTo<GoogleConnection, $this>
     */
    public function googleConnection(): BelongsTo
    {
        return $this->belongsTo(GoogleConnection::class);
    }

    /**
     * @return HasMany<Publication, $this>
     */
    public function publications(): HasMany
    {
        return $this->hasMany(Publication::class);
    }

    /**
     * @return HasMany<SocialAccountInsight, $this>
     */
    public function insights(): HasMany
    {
        return $this->hasMany(SocialAccountInsight::class);
    }

    /**
     * The newest follower count, whatever its source.
     *
     * @return HasOne<SocialAccountInsight, $this>
     */
    public function latestInsight(): HasOne
    {
        return $this->hasOne(SocialAccountInsight::class)->ofMany(['as_of' => 'max', 'id' => 'max']);
    }
}
