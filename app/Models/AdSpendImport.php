<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\ImportStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A spreadsheet of daily spend for one ad account. `errors` holds the
 * first rows that could not be read: [{row, message}].
 */
#[Fillable([
    'organization_id', 'workspace_id', 'ad_account_id', 'user_id', 'file_name', 'file_path', 'file_hash', 'file_size', 'format', 'headers',
    'column_map', 'status',
])]
#[Hidden(['file_path'])]
class AdSpendImport extends Model
{
    use BelongsToOrganization, BelongsToWorkspace;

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
            'date_from' => 'date',
            'date_until' => 'date',
            'completed_at' => 'datetime',
            'total_rows' => 'integer',
            'imported_rows' => 'integer',
            'failed_rows' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<AdAccount, $this>
     */
    public function adAccount(): BelongsTo
    {
        return $this->belongsTo(AdAccount::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
