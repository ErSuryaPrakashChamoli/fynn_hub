<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\AudienceSegment;
use App\Models\User;

/**
 * An audience a campaign used stays, so the campaign keeps its audience.
 */
class AudienceSegmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, AudienceSegment $segment): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, AudienceSegment $segment): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, AudienceSegment $segment): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && ! $segment->campaigns()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
