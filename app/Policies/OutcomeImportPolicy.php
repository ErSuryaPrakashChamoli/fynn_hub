<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Outcome imports change leads' sales progress and hold customer details
 * from uploaded files: only members who may change leads see them.
 */
class OutcomeImportPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageLeads;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageLeads;
    }
}
