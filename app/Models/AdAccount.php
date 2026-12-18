<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use Database\Factories\AdAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A client's advertising account. Its daily campaign spend comes from
 * spreadsheet imports or from the platform's API: for Meta through a
 * connected Meta Business token (`meta_connection_id`), for Google Ads
 * through a connected Google account (`google_connection_id`), directly or
 * through the manager account `login_customer_id`, for LinkedIn through a
 * connected LinkedIn member (`ad_platform_connection_id`).
 */
#[Fillable([
    'organization_id', 'workspace_id', 'platform', 'name', 'external_id', 'currency', 'source', 'meta_connection_id', 'google_connection_id', 'login_customer_id', 'ad_platform_connection_id', 'is_active',
    'last_synced_at', 'last_sync_error', 'created_by_user_id',
])]
class AdAccount extends Model
{
    /** @use HasFactory<AdAccountFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => AdPlatform::class,
            'source' => AdDataSource::class,
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MetaConnection, $this>
     */
    public function metaConnection(): BelongsTo
    {
        return $this->belongsTo(MetaConnection::class);
    }

    /**
     * @return BelongsTo<GoogleConnection, $this>
     */
    public function googleConnection(): BelongsTo
    {
        return $this->belongsTo(GoogleConnection::class);
    }

    /**
     * @return BelongsTo<AdPlatformConnection, $this>
     */
    public function adPlatformConnection(): BelongsTo
    {
        return $this->belongsTo(AdPlatformConnection::class);
    }

    /**
     * The alert raised while its spend cannot be read from the platform.
     */
    public function syncAlertKey(): string
    {
        return 'ad_account.sync.'.$this->getKey();
    }

    /**
     * @return HasMany<AdSpendSnapshot, $this>
     */
    public function snapshots(): HasMany
    {
        return $this->hasMany(AdSpendSnapshot::class);
    }

    /**
     * @return HasMany<AdSpendImport, $this>
     */
    public function imports(): HasMany
    {
        return $this->hasMany(AdSpendImport::class);
    }
}
