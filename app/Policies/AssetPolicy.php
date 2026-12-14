<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * The asset library: the team sees and uses every asset of its clients;
 * a client user sees the assets of their own workspaces that were shared
 * with them. Assets are archived, never deleted, so content keeps them.
 */
class AssetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewContent) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function view(User $user, Asset $asset): bool
    {
        return $user->hasPermission(Permission::ViewContent)
            || ($user->hasPermission(Permission::UseClientPortal)
                && $asset->shared_with_client
                && in_array($asset->workspace_id, TenantContext::workspaceIds() ?? [], true));
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageAssets);
    }

    public function update(User $user, Asset $asset): bool
    {
        return $user->hasPermission(Permission::ManageAssets);
    }

    public function download(User $user, Asset $asset): bool
    {
        return $this->view($user, $asset);
    }

    public function delete(User $user, Asset $asset): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
