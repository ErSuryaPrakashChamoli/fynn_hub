<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SeoKeyword;
use App\Models\User;

/**
 * Tracked keywords; removing one removes its ranking history.
 */
class SeoKeywordPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, SeoKeyword $keyword): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, SeoKeyword $keyword): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, SeoKeyword $keyword): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }
}
