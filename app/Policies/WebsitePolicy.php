<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Models\Website;

/**
 * Websites are switched off, never deleted, so their history stays.
 */
class WebsitePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, Website $website): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, Website $website): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, Website $website): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
