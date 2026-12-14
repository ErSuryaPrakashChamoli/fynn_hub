<?php

namespace App\Policies;

use App\Enums\Permission;

class LeadSourcePolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageSources;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageSources;
    }
}
