<?php

namespace App\Policies;

use App\Enums\Permission;

class MetaLeadFormPolicy extends PermissionPolicy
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
