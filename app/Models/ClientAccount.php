<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\AccountAccess;
use App\Enums\AccountPlatform;
use Database\Factories\ClientAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A client's website, social profile, ad account or analytics property,
 * and whether the agency has access to it. Holds no credentials.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'brand_id', 'platform', 'name', 'url', 'handle', 'external_id',
    'access_status', 'owned_by', 'access_verified_at', 'notes',
])]
class ClientAccount extends Model
{
    /** @use HasFactory<ClientAccountFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => AccountPlatform::class,
            'access_status' => AccountAccess::class,
            'access_verified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }
}
