<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Client accounts: visible to the agency team, managed by account managers
 * and administrators. Client users see them only through the client portal.
 */
class ClientAccountPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewClients;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageClients;
    }
}
