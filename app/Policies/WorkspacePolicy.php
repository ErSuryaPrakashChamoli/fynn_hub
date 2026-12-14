<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Workspaces are archived, never deleted: leads and reports keep pointing
 * at them.
 */
class WorkspacePolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageWorkspaces;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageWorkspaces;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
