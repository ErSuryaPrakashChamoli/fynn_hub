<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ReputationSource;
use App\Models\User;

/**
 * Review sources are switched off, never deleted, so their reviews stay.
 */
class ReputationSourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, ReputationSource $source): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, ReputationSource $source): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, ReputationSource $source): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
