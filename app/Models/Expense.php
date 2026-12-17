<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\AssetScanStatus;
use App\Enums\ExpenseCategory;
use App\Services\Content\Scanning\ScannedUpload;
use App\Services\Content\Scanning\UploadScans;
use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Money the organization spent: for a client (the workspace), or on
 * itself when no client is named. `amount` is what was paid, tax
 * included; `tax_amount` the part of it the organization can claim back.
 * A billable expense is charged on to the client at cost (what was paid
 * less the tax claimed back) on one of the client's invoices: it then
 * points to that invoice line, and is freed again if the line is removed
 * from the draft or its invoice is voided.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'service_agreement_id', 'project_id', 'category', 'description', 'vendor', 'spent_on', 'currency', 'amount', 'tax_amount', 'billable',
    'invoice_line_id', 'receipt_disk', 'receipt_path', 'receipt_name', 'notes', 'created_by_user_id',
])]
class Expense extends Model implements ScannedUpload
{
    /** @use HasFactory<ExpenseFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * A receipt is kept on the configured receipts disk and held back until
     * its malware scan passes; a replaced or removed receipt, or one whose
     * expense is deleted, is deleted from it.
     */
    protected static function booted(): void
    {
        static::saving(function (Expense $expense): void {
            if ($expense->workspace_id === null) {
                $expense->service_agreement_id = null;
                $expense->project_id = null;
            }

            if ($expense->service_agreement_id !== null && ! ServiceAgreement::query()->whereKey($expense->service_agreement_id)->where('workspace_id', $expense->workspace_id)->exists()) {
                throw ValidationException::withMessages(['service_agreement_id' => 'Choose one of this client\'s service agreements.']);
            }

            if ($expense->project_id !== null && ! Project::query()->whereKey($expense->project_id)->where('workspace_id', $expense->workspace_id)->exists()) {
                throw ValidationException::withMessages(['project_id' => 'Choose one of this client\'s projects.']);
            }

            if ($expense->isDirty('receipt_path')) {
                $expense->receipt_disk = filled($expense->receipt_path) ? (string) config('fynnhub.finance.receipts_disk') : null;
                $expense->receipt_name = filled($expense->receipt_path) ? $expense->receipt_name : null;
                $expense->fillScan(filled($expense->receipt_path) ? AssetScanStatus::Pending : null);
            }
        });

        static::created(function (Expense $expense): void {
            app(UploadScans::class)->queue($expense);
        });

        static::updated(function (Expense $expense): void {
            if (! $expense->wasChanged('receipt_path')) {
                return;
            }

            if (filled($expense->getOriginal('receipt_path')) && filled($expense->getOriginal('receipt_disk'))) {
                Storage::disk((string) $expense->getOriginal('receipt_disk'))->delete((string) $expense->getOriginal('receipt_path'));
            }

            app(UploadScans::class)->queue($expense);
        });

        static::deleted(function (Expense $expense): void {
            if (filled($expense->receipt_path) && filled($expense->receipt_disk)) {
                Storage::disk($expense->receipt_disk)->delete($expense->receipt_path);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => ExpenseCategory::class,
            'spent_on' => 'date',
            'amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'billable' => 'boolean',
            'receipt_scan_status' => AssetScanStatus::class,
            'receipt_scanned_at' => 'datetime',
        ];
    }

    /**
     * The audit trail names an expense by its description.
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => (string) $this->description);
    }

    /**
     * @return array{disk: string, path: string, name: string}|null
     */
    public function scannedFile(): ?array
    {
        if (blank($this->receipt_path) || blank($this->receipt_disk)) {
            return null;
        }

        return ['disk' => $this->receipt_disk, 'path' => $this->receipt_path, 'name' => $this->receipt_name ?? basename($this->receipt_path)];
    }

    public function scanStatus(): ?AssetScanStatus
    {
        return $this->receipt_scan_status;
    }

    public function fillScan(?AssetScanStatus $status, ?string $detail = null): void
    {
        $this->forceFill([
            'receipt_scan_status' => $status,
            'receipt_scan_detail' => $detail,
            'receipt_scanned_at' => in_array($status, [null, AssetScanStatus::Pending], true) ? null : now(),
        ]);
    }

    public function scannedFileLabel(): string
    {
        return "Receipt for \"{$this->description}\"";
    }

    /**
     * What the client is charged, in minor units: the amount paid less
     * the tax claimed back.
     */
    public function rebillMinor(): int
    {
        return max(0, Invoice::toMinor($this->amount) - Invoice::toMinor($this->tax_amount));
    }

    public function isBilled(): bool
    {
        return $this->invoice_line_id !== null;
    }

    /**
     * Billable expenses not yet on an invoice.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUnbilled(Builder $query): void
    {
        $query->where('billable', true)->whereNull('invoice_line_id');
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<InvoiceLine, $this>
     */
    public function invoiceLine(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<ServiceAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(ServiceAgreement::class, 'service_agreement_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
