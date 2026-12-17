<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/**
 * Milestones are shown to the client with their project; the delivery team
 * manages them.
 */
class ProjectMilestonePolicy extends PermissionPolicy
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
