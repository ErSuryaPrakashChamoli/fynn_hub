<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;

/**
 * Workspaces (clients or brands): administrators create and archive them;
 * the agency team sees client profiles and account managers keep them up
 * to date. Members limited to some workspaces see only those. Workspaces
 * are archived, never deleted: leads and reports keep pointing at them.
 */
class WorkspacePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ManageWorkspaces) || $user->hasPermission(Permission::ViewClients);
    }

    public function view(User $user, Workspace $workspace): bool
    {
        $visible = TenantContext::workspaceIds();

        return $this->viewAny($user) && ($visible === null || in_array($workspace->getKey(), $visible, true));
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageWorkspaces);
    }

    /**
     * Profile details: administrators and account managers.
     */
    public function update(User $user, Workspace $workspace): bool
    {
        return $this->view($user, $workspace)
            && ($user->hasPermission(Permission::ManageWorkspaces) || $user->hasPermission(Permission::ManageClients));
    }

    /**
     * Archiving and restoring: administrators only.
     */
    public function archive(User $user, Workspace $workspace): bool
    {
        return $user->hasPermission(Permission::ManageWorkspaces);
    }

    public function delete(User $user, Workspace $workspace): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
