<?php

namespace App\Policies;

use App\Enums\Permission;

class SourceFieldMappingPolicy extends PermissionPolicy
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
