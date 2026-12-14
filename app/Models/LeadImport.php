<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\ImportStatus;
use Database\Factories\LeadImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A spreadsheet of leads (CSV or Excel) and the outcome of importing it.
 * `column_map` maps each FynnHub field to a column header of the file.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'lead_source_id', 'user_id', 'file_name', 'file_path', 'file_hash', 'file_size',
    'format', 'headers', 'column_map', 'consent_declared', 'consent_wording', 'status', 'total_rows', 'created_rows',
    'repeat_rows', 'already_imported_rows', 'failed_rows', 'error', 'started_at', 'completed_at',
])]
class LeadImport extends Model
{
    /** @use HasFactory<LeadImportFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'column_map' => 'array',
            'consent_declared' => 'boolean',
            'status' => ImportStatus::class,
            'file_size' => 'integer',
            'total_rows' => 'integer',
            'created_rows' => 'integer',
            'repeat_rows' => 'integer',
            'already_imported_rows' => 'integer',
            'failed_rows' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<LeadImportRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(LeadImportRow::class);
    }
}
