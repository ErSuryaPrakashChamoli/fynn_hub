<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The service catalogue. A service that agreements use is deactivated,
 * never deleted.
 */
class ServicePolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageServices;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageServices;
    }

    public function delete(User $user, Model $model): bool
    {
        return $model instanceof Service && $this->canManage($user) && ! $model->agreements()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
