<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SeoProject;
use App\Models\User;

/**
 * SEO projects are switched off, never deleted, so their history stays.
 */
class SeoProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, SeoProject $project): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, SeoProject $project): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, SeoProject $project): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
