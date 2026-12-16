<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Creator;
use App\Models\User;

/**
 * The creator database belongs to the organisation's marketing staff.
 * Creators are switched off, never deleted, so past campaigns keep them.
 */
class CreatorPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, Creator $creator): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, Creator $creator): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    /**
     * Seeing a creator's email and phone in full.
     */
    public function viewContactDetails(User $user, Creator $creator): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, Creator $creator): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
