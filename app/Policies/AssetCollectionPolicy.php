<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\AssetCollection;
use App\Models\User;

/**
 * Collections group assets; deleting one keeps its assets.
 */
class AssetCollectionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewContent);
    }

    public function view(User $user, AssetCollection $collection): bool
    {
        return $user->hasPermission(Permission::ViewContent);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageAssets);
    }

    public function update(User $user, AssetCollection $collection): bool
    {
        return $user->hasPermission(Permission::ManageAssets);
    }

    public function delete(User $user, AssetCollection $collection): bool
    {
        return $user->hasPermission(Permission::ManageAssets);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasPermission(Permission::ManageAssets);
    }
}
