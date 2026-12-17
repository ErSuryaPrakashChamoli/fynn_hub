<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use Database\Factories\DltEntityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A client (or the organisation) registered as a principal entity on DLT,
 * with the links and call-back numbers it registered as calls to action.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'entity_id', 'registered_links', 'registered_numbers', 'created_by_user_id'])]
class DltEntity extends Model
{
    /** @use HasFactory<DltEntityFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'registered_links' => 'array',
            'registered_numbers' => 'array',
        ];
    }

    /**
     * @return HasMany<SmsHeader, $this>
     */
    public function headers(): HasMany
    {
        return $this->hasMany(SmsHeader::class);
    }
}
