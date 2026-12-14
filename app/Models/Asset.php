<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\AssetRights;
use App\Enums\AssetType;
use Database\Factories\AssetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A creative asset in a client's library. Its files are versions; the
 * current version is the latest one that may be used (scanned clean).
 */
#[Fillable([
    'organization_id', 'workspace_id', 'brand_id', 'title', 'description', 'type', 'tags', 'rights', 'rights_holder',
    'license_reference', 'rights_expire_on', 'shared_with_client', 'uploaded_by_user_id', 'archived_at',
])]
class Asset extends Model
{
    /** @use HasFactory<AssetFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AssetType::class,
            'tags' => 'array',
            'rights' => AssetRights::class,
            'rights_expire_on' => 'date',
            'shared_with_client' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * Usable: not archived, a clean current file and rights not expired.
     */
    public function isUsable(): bool
    {
        return $this->archived_at === null && $this->current_version_id !== null && ! $this->rightsExpired();
    }

    public function rightsExpired(): bool
    {
        return $this->rights_expire_on !== null && $this->rights_expire_on->lt(today());
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->whereNull('archived_at')
            ->whereNotNull('current_version_id')
            ->where(fn (Builder $query) => $query->whereNull('rights_expire_on')->orWhereDate('rights_expire_on', '>=', today()));
    }

    /**
     * @return BelongsTo<AssetVersion, $this>
     */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(AssetVersion::class, 'current_version_id');
    }

    /**
     * @return HasMany<AssetVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(AssetVersion::class);
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return BelongsToMany<AssetCollection, $this>
     */
    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(AssetCollection::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}
