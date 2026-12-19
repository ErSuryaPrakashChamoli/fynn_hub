<?php

namespace App\Policies;

use App\Models\PlanPrice;
use App\Models\User;

/**
 * What FLI costs is set by platform administrators only.
 */
class PlanPricePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function update(User $user, PlanPrice $planPrice): bool
    {
        return $user->isPlatformAdmin();
    }

    public function delete(User $user, PlanPrice $planPrice): bool
    {
        return $user->isPlatformAdmin();
    }
}
