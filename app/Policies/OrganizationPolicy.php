<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Organization;
use App\Models\User;

/**
 * Creating organizations is platform administration; changing one needs the
 * Manage organization permission inside it.
 */
class OrganizationPolicy
{
    public function create(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function update(User $user, Organization $organization): bool
    {
        return $user->is_active !== false
            && $user->membershipIn($organization)?->role?->grants(Permission::ManageOrganization) === true;
    }
}
