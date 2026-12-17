<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Departments are set up by those who manage the organization's members.
 */
class DepartmentPolicy extends PermissionPolicy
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
