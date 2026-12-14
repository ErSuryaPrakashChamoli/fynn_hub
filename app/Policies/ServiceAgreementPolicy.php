<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ServiceAgreement;
use App\Models\User;

/**
 * Client service agreements: the delivery team sees them, account managers
 * and administrators set them up. They are ended, never deleted, so
 * delivery history keeps its terms.
 */
class ServiceAgreementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewDelivery);
    }

    public function view(User $user, ServiceAgreement $agreement): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageServices);
    }

    public function update(User $user, ServiceAgreement $agreement): bool
    {
        return $user->hasPermission(Permission::ManageServices);
    }

    public function delete(User $user, ServiceAgreement $agreement): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
