<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * The agency's sales pipeline: only people who sell see it.
 */
class ProspectPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageProspects;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageProspects;
    }
}
