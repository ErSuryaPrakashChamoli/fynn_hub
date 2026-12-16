<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\CreatorCampaign;
use App\Models\User;

/**
 * Creator campaigns are completed or cancelled, never deleted, so their
 * results stay.
 */
class CreatorCampaignPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, CreatorCampaign $campaign): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, CreatorCampaign $campaign): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, CreatorCampaign $campaign): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
