<?php

namespace App\Policies;

use App\Enums\Permission;

class LmsStatusMappingPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageStatusMappings;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageStatusMappings;
    }
}
