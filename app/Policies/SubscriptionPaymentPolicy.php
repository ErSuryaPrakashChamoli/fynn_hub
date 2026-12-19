<?php

namespace App\Policies;

use App\Models\SubscriptionPayment;
use App\Models\User;

/**
 * Every organization's payments for FLI are for platform administrators
 * only; an organization's owners see their own on the Subscription page.
 * Payments come from the provider and are never made or deleted by hand.
 */
class SubscriptionPaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function update(User $user, SubscriptionPayment $subscriptionPayment): bool
    {
        return $user->isPlatformAdmin();
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, SubscriptionPayment $subscriptionPayment): bool
    {
        return false;
    }
}
