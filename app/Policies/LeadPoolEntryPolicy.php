<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Pool entries are read-only in the panel: they change only through claims
 * from the LMS and the expiry run.
 */
class LeadPoolEntryPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewLeads;
    }
}
