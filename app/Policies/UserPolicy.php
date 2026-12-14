<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Users are deactivated rather than deleted. Nobody can lock themselves out.
 */
class UserPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageUsers;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageUsers;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function deactivate(User $user, User $target): bool
    {
        return $this->canManage($user) && $user->isNot($target);
    }
}
