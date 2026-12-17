<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/**
 * The delivery team sees and runs projects; client users see their own
 * clients' projects (the workspace scope limits which).
 */
class ProjectPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewDelivery;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageDelivery;
    }

    public function viewAny(User $user): bool
    {
        return parent::viewAny($user) || $user->hasPermission(Permission::UseClientPortal);
    }
}
