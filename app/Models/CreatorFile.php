<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\AssetScanStatus;
use App\Enums\CreatorDraftReview;
use App\Enums\CreatorFileKind;
use App\Services\Content\Scanning\ScannedUpload;
use App\Support\Tenancy\TenantContext;
use Database\Factories\CreatorFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file of creator work on a private disk, held back until its malware
 * scan passes: an attachment of a campaign brief, a draft a creator sent
 * for approval (numbered per piece of content, with its review), or the
 * evidence of an audience report. Brief and draft files belong to the
 * client's workspace; audience evidence belongs to the organisation, as
 * creators do.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'kind', 'creator_campaign_id', 'creator_deliverable_id', 'creator_audience_report_id', 'version',
    'disk', 'path', 'file_name', 'mime_type', 'size', 'sha256', 'note', 'uploaded_by_user_id',
])]
class CreatorFile extends Model implements ScannedUpload
{
    /** @use HasFactory<CreatorFileFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * Members limited to some workspaces see the files of those
     * workspaces and the organisation's own (audience evidence).
     */
    protected static function booted(): void
    {
        static::addGlobalScope('workspace', function (Builder $query): void {
            $workspaceIds = TenantContext::workspaceIds();

            if ($workspaceIds !== null) {
                $query->where(fn (Builder $query): Builder => $query->whereNull($query->qualifyColumn('workspace_id'))->orWhereIn($query->qualifyColumn('workspace_id'), $workspaceIds));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CreatorFileKind::class,
            'version' => 'integer',
            'size' => 'integer',
            'scan_status' => AssetScanStatus::class,
            'scanned_at' => 'datetime',
            'review_status' => CreatorDraftReview::class,
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CreatorCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(CreatorCampaign::class, 'creator_campaign_id');
    }

    /**
     * @return BelongsTo<CreatorDeliverable, $this>
     */
    public function deliverable(): BelongsTo
    {
        return $this->belongsTo(CreatorDeliverable::class, 'creator_deliverable_id');
    }

    /**
     * @return BelongsTo<CreatorAudienceReport, $this>
     */
    public function audienceReport(): BelongsTo
    {
        return $this->belongsTo(CreatorAudienceReport::class, 'creator_audience_report_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * @return array{disk: string, path: string, name: string}
     */
    public function scannedFile(): array
    {
        return ['disk' => (string) $this->disk, 'path' => (string) $this->path, 'name' => (string) $this->file_name];
    }

    public function scanStatus(): AssetScanStatus
    {
        return $this->scan_status ?? AssetScanStatus::NotScanned;
    }

    public function fillScan(?AssetScanStatus $status, ?string $detail = null): void
    {
        $this->forceFill([
            'scan_status' => $status ?? AssetScanStatus::NotScanned,
            'scan_detail' => $detail,
            'scanned_at' => $status === AssetScanStatus::Pending ? null : now(),
        ]);
    }

    public function scannedFileLabel(): string
    {
        return match ($this->kind) {
            CreatorFileKind::Draft => "Draft {$this->version} of \"".($this->deliverable?->title ?? 'creator content').'"',
            CreatorFileKind::Brief => 'Brief attachment "'.$this->file_name.'"',
            CreatorFileKind::Audience => 'Audience evidence "'.$this->file_name.'"',
        };
    }
}
