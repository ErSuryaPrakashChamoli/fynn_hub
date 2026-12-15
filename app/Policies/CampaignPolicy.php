<?php

namespace App\Policies;

use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\User;

/**
 * A campaign changes, or is removed, only while it is a draft; once
 * scheduled it can only be cancelled.
 */
class CampaignPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, Campaign $campaign): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, Campaign $campaign): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && $campaign->status === CampaignStatus::Draft;
    }

    /**
     * Schedule, send or cancel.
     */
    public function send(User $user, Campaign $campaign): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, Campaign $campaign): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && $campaign->status === CampaignStatus::Draft;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
