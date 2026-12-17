<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\MarketingCampaign;
use App\Models\User;

/**
 * A cross-channel campaign only groups figures kept elsewhere, so deleting
 * it loses no spend, lead or message.
 */
class MarketingCampaignPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, MarketingCampaign $campaign): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, MarketingCampaign $campaign): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, MarketingCampaign $campaign): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
