<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ReputationItem;
use App\Models\User;

/**
 * Reviews and mentions are never deleted: they are answered, or closed
 * as needing no response, through the Reputation service.
 */
class ReputationItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, ReputationItem $item): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, ReputationItem $item): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, ReputationItem $item): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
