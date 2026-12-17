<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\CreatorProfile;
use App\Models\User;

/**
 * A creator's other profiles; removing one keeps its audience history.
 */
class CreatorProfilePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, CreatorProfile $profile): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, CreatorProfile $profile): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, CreatorProfile $profile): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
