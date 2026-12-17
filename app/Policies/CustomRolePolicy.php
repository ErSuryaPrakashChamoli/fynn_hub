<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Custom roles are managed by those who manage the organization's members.
 */
class CustomRolePolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageUsers;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageUsers;
    }
}
