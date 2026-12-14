<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Distribution policies are never deleted: their versions explain past
 * decisions. Deactivate a policy instead.
 */
class DistributionPolicyPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageDistribution;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageDistribution;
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
