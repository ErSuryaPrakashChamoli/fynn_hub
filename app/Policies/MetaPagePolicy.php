<?php

namespace App\Policies;

use App\Enums\Permission;

class MetaPagePolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageIntegrations;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageIntegrations;
    }
}
