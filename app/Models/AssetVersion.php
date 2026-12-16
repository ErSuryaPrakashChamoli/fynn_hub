<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\AssetScanStatus;
use App\Enums\RenditionKind;
use Database\Factories\AssetVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One uploaded file of an asset, with its checksum and malware scan
 * result. Versions are never changed after the scan, only added; what
 * FFmpeg makes from a video is stored beside it as renditions.
 */
#[Fillable([
    'organization_id', 'asset_id', 'number', 'disk', 'path', 'original_name', 'mime_type', 'size', 'sha256', 'width', 'height',
    'duration_ms', 'codec', 'probed_at', 'scan_status', 'scanned_at', 'scan_detail', 'notes', 'uploaded_by_user_id',
])]
#[Hidden(['disk', 'path'])]
class AssetVersion extends Model
{
    /** @use HasFactory<AssetVersionFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'probed_at' => 'datetime',
            'scan_status' => AssetScanStatus::class,
            'scanned_at' => 'datetime',
        ];
    }

    public function isUsable(): bool
    {
        return $this->scan_status->isUsable();
    }

    public function isVideo(): bool
    {
        return str_starts_with((string) $this->mime_type, 'video/');
    }

    public function isImage(): bool
    {
        return in_array($this->mime_type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * @return HasMany<AssetRendition, $this>
     */
    public function renditions(): HasMany
    {
        return $this->hasMany(AssetRendition::class);
    }

    /**
     * The ready rendition of this kind, or null.
     */
    public function readyRendition(RenditionKind $kind): ?AssetRendition
    {
        $rendition = $this->renditions->firstWhere('kind', $kind);

        return $rendition?->isReady() ? $rendition : null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}
