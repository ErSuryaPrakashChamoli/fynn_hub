<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\CreatorCollaboration;
use App\Models\User;

/**
 * Creators in a campaign change through the campaign's rules
 * (CreatorCampaigns); a dropped creator is declined or cancelled, never
 * deleted.
 */
class CreatorCollaborationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, CreatorCollaboration $collaboration): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, CreatorCollaboration $collaboration): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, CreatorCollaboration $collaboration): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
