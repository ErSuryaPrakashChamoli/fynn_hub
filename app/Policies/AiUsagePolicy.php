<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Read-only: usage records are written by the AI gateway and never changed.
 * Seen by the members who decide whether the organization uses AI.
 */
class AiUsagePolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageOrganization;
    }
}
