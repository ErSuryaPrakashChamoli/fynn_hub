<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Tasks are the delivery team's internal work: client users do not see them.
 */
class ProjectTaskPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewDelivery;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageDelivery;
    }
}
