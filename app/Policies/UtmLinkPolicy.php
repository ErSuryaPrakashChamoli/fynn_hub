<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Models\UtmLink;

/**
 * Campaign links are kept as built: shared links must keep working, so they
 * are not edited, only removed from the list.
 */
class UtmLinkPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, UtmLink $link): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, UtmLink $link): bool
    {
        return false;
    }

    public function delete(User $user, UtmLink $link): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
