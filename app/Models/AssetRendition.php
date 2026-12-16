<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\RenditionKind;
use App\Enums\RenditionStatus;
use Database\Factories\AssetRenditionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file FFmpeg made, or is making, from a clean video version: its
 * thumbnail, preview or a platform version. Stored next to the original,
 * which it never replaces.
 */
#[Fillable([
    'organization_id', 'asset_version_id', 'kind', 'status', 'disk', 'path', 'mime_type', 'size', 'width', 'height',
    'duration_ms', 'error', 'processed_at',
])]
#[Hidden(['disk', 'path'])]
class AssetRendition extends Model
{
    /** @use HasFactory<AssetRenditionFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => RenditionKind::class,
            'status' => RenditionStatus::class,
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    public function isReady(): bool
    {
        return $this->status === RenditionStatus::Ready && $this->path !== null;
    }

    /**
     * @return BelongsTo<AssetVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(AssetVersion::class, 'asset_version_id');
    }
}
