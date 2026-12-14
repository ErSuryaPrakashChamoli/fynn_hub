<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\AdAccount;
use App\Models\User;

/**
 * Ad accounts are switched off, never deleted, so their spend history stays.
 */
class AdAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, AdAccount $account): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, AdAccount $account): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, AdAccount $account): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
