<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\MarketingCampaignChannel;
use App\Models\User;

/**
 * Parts of a cross-channel campaign are added and taken out by members
 * who manage marketing; only an ad part's budget can change.
 */
class MarketingCampaignChannelPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, MarketingCampaignChannel $channel): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, MarketingCampaignChannel $channel): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && $channel->kind->isAd();
    }

    public function delete(User $user, MarketingCampaignChannel $channel): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
