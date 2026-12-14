<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/**
 * Part of a content item's history: seen with the item, never changed.
 */
class ContentVersionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewContent) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user): bool
    {
        return false;
    }

    public function delete(User $user): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
