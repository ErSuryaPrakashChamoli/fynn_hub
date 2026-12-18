<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\ImportStatus;
use Database\Factories\OutcomeImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A spreadsheet of sales progress (step reached, outcome, amount) for
 * leads no LMS holds. `errors` holds the first rows that could not be
 * recorded: [{row, message}].
 */
#[Fillable([
    'organization_id', 'user_id', 'file_name', 'file_path', 'file_hash', 'file_size', 'format', 'headers', 'column_map', 'status',
])]
#[Hidden(['file_path'])]
class OutcomeImport extends Model
{
    /** @use HasFactory<OutcomeImportFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'column_map' => 'array',
            'status' => ImportStatus::class,
            'errors' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'total_rows' => 'integer',
            'recorded_rows' => 'integer',
            'unchanged_rows' => 'integer',
            'failed_rows' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
