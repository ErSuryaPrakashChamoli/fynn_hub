<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ReputationPlatform;
use Database\Factories\ReputationSourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Where a client is reviewed or mentioned. Switched off, never deleted,
 * so its reviews stay. A Google source can read its reviews from a
 * Business Profile location (`gbp_location`) through a connected Google
 * account.
 */
#[Fillable(['organization_id', 'workspace_id', 'platform', 'name', 'url', 'is_active', 'created_by_user_id'])]
class ReputationSource extends Model
{
    /** @use HasFactory<ReputationSourceFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => ReputationPlatform::class,
            'is_active' => 'boolean',
            'gbp_imported_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<ReputationItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ReputationItem::class);
    }

    /**
     * The Google account its reviews are read through.
     *
     * @return BelongsTo<GoogleConnection, $this>
     */
    public function googleConnection(): BelongsTo
    {
        return $this->belongsTo(GoogleConnection::class);
    }

    public function importsGoogleReviews(): bool
    {
        return $this->google_connection_id !== null && filled($this->gbp_location);
    }
}
