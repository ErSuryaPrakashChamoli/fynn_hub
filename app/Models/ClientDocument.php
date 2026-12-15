<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\AssetScanStatus;
use App\Enums\ClientDocumentStatus;
use App\Enums\ClientDocumentType;
use App\Services\Content\Scanning\ScannedUpload;
use Database\Factories\ClientDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file of a client (workspace) or a prospect: proposal, quotation,
 * contract, agreement, brief, guidelines... stored on a private disk and
 * served only through an authorized download. Client users see a document
 * only when it is shared with them. Documents with an expiry date raise a
 * renewal alert `renewal_notice_days` before it. The file is held back
 * until its malware scan passes.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'prospect_id', 'brand_id', 'type', 'title', 'status', 'disk', 'path', 'file_name',
    'mime_type', 'size', 'sha256', 'shared_with_client', 'effective_on', 'expires_on', 'renewal_notice_days',
    'renewal_alerted_at', 'value', 'currency', 'notes', 'uploaded_by_user_id',
])]
class ClientDocument extends Model implements ScannedUpload
{
    /** @use HasFactory<ClientDocumentFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ClientDocumentType::class,
            'status' => ClientDocumentStatus::class,
            'size' => 'integer',
            'shared_with_client' => 'boolean',
            'effective_on' => 'date',
            'expires_on' => 'date',
            'renewal_notice_days' => 'integer',
            'renewal_alerted_at' => 'datetime',
            'value' => 'decimal:2',
            'scan_status' => AssetScanStatus::class,
            'scanned_at' => 'datetime',
        ];
    }

    /**
     * The audit trail names a document by its title.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => (string) $this->title);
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
        return "Document \"{$this->title}\"";
    }

    /**
     * Documents whose file may be served: clean, or unscanned where
     * unscanned files are allowed.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithUsableFile(Builder $query): void
    {
        $query->whereIn('scan_status', AssetScanStatus::usableValues());
    }

    /**
     * Days of notice before expiry: the document's own, else the default.
     */
    public function noticeDays(): int
    {
        return $this->renewal_notice_days ?? (int) config('fynnhub.clients.renewal_notice_days');
    }

    /**
     * @return BelongsTo<Prospect, $this>
     */
    public function prospect(): BelongsTo
    {
        return $this->belongsTo(Prospect::class);
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}
