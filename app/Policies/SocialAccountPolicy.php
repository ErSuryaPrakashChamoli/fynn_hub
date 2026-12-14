<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SocialAccount;
use App\Models\User;

/**
 * Social accounts are the places a client's content is posted. They are
 * disabled, never deleted, so the history of their posts stays.
 */
class SocialAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewContent);
    }

    public function view(User $user, SocialAccount $account): bool
    {
        return $user->hasPermission(Permission::ViewContent);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageSocial);
    }

    public function update(User $user, SocialAccount $account): bool
    {
        return $user->hasPermission(Permission::ManageSocial);
    }

    public function delete(User $user, SocialAccount $account): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
