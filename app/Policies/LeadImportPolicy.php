<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Imports hold customer data from uploaded files: only members who may
 * import leads see them.
 */
class LeadImportPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ImportLeads;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ImportLeads;
    }
}
