<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\ImportRowStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The outcome of one spreadsheet row. `values` (the row as uploaded,
 * encrypted) is kept only for failed rows.
 */
#[Fillable(['organization_id', 'lead_import_id', 'row_number', 'status', 'lead_id', 'errors', 'values'])]
#[Hidden(['values'])]
class LeadImportRow extends Model
{
    use BelongsToOrganization;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ImportRowStatus::class,
            'row_number' => 'integer',
            'errors' => 'array',
            'values' => 'encrypted:array',
        ];
    }

    /**
     * @return BelongsTo<LeadImport, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(LeadImport::class, 'lead_import_id');
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
