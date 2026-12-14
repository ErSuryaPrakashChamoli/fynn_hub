<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/**
 * Asset file history, for the team. Versions are added by upload, never
 * edited or deleted by hand.
 */
class AssetVersionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewContent);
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
