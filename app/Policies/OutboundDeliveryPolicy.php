<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\OutboundDelivery;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class OutboundDeliveryPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewDeliveries;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::RetryDeliveries;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * Not for a lead whose person had their data erased: there is nothing
     * left to send.
     */
    public function retry(User $user, Model $model): bool
    {
        return $this->canManage($user) && ! ($model instanceof OutboundDelivery && $model->lead?->isErased() === true);
    }
}
