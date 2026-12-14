<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ServiceCategory;
use Database\Factories\ServiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An entry of the organization's service catalogue. `default_commitments`
 * (a list of {kind, quantity}) pre-fills new agreements for the service.
 */
#[Fillable(['organization_id', 'name', 'category', 'description', 'default_monthly_fee', 'default_commitments', 'is_active', 'sort_order'])]
class Service extends Model
{
    /** @use HasFactory<ServiceFactory> */
    use BelongsToOrganization, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => ServiceCategory::class,
            'default_monthly_fee' => 'decimal:2',
            'default_commitments' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<ServiceAgreement, $this>
     */
    public function agreements(): HasMany
    {
        return $this->hasMany(ServiceAgreement::class);
    }
}
