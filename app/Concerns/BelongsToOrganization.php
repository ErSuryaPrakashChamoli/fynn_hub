<?php

namespace App\Concerns;

use App\Models\Organization;
use App\Support\Tenancy\OrganizationScope;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantOwnershipException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Makes a model tenant-owned: queries are limited to the current
 * organization, new rows take the current organization, and a row can never
 * be created for another organization than the current one.
 *
 * Models whose rows may be platform-level (logs, alerts) override
 * organizationIsOptional() to return true.
 *
 * @mixin Model
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope(new OrganizationScope);

        static::creating(function (Model $model): void {
            $current = TenantContext::id();
            $owner = $model->getAttribute('organization_id');

            if ($owner === null && $current !== null) {
                $model->setAttribute('organization_id', $current);

                return;
            }

            if ($owner !== null && $current !== null && (int) $owner !== $current) {
                throw new TenantOwnershipException(sprintf('Cannot create a %s for organization %d while working as organization %d.', class_basename($model), $owner, $current));
            }

            if ($owner === null && ! $model->organizationIsOptional()) {
                throw new TenantOwnershipException(sprintf('A %s must belong to an organization, but no tenant is set.', class_basename($model)));
            }
        });
    }

    /**
     * Whether rows may exist without an organization (platform-level rows).
     */
    public function organizationIsOptional(): bool
    {
        return false;
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
