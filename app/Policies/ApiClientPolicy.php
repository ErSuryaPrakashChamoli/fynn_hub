<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * API clients are revoked, never deleted, so their history stays traceable.
 */
class ApiClientPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageApiClients;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageApiClients;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
