<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use Database\Factories\AssetCollectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A named group of a client's assets.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'description'])]
class AssetCollection extends Model
{
    /** @use HasFactory<AssetCollectionFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return BelongsToMany<Asset, $this>
     */
    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class);
    }
}
