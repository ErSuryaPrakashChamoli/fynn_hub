<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ListeningTerm;
use App\Models\User;

/**
 * Tracked terms are read by those who see marketing and changed by those
 * who manage it. Removing one removes its matches, not the mentions.
 */
class ListeningTermPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, ListeningTerm $term): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, ListeningTerm $term): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, ListeningTerm $term): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
