<?php

namespace App\Policies;

use App\Enums\Permission;

class ProductAliasPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageProducts;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageProducts;
    }
}
