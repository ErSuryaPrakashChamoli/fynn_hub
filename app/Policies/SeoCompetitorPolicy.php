<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SeoCompetitor;
use App\Models\User;

/**
 * A client's competitors in search; removing one removes its positions.
 */
class SeoCompetitorPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, SeoCompetitor $competitor): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, SeoCompetitor $competitor): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, SeoCompetitor $competitor): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
