<?php

namespace App\Policies;

use App\Enums\CreatorDeliverableStatus;
use App\Enums\Permission;
use App\Models\CreatorDeliverable;
use App\Models\User;

/**
 * Creator content changes through the campaign's rules (CreatorCampaigns):
 * moved on, published, or marked missed. Only planned content that never
 * went further can be deleted.
 */
class CreatorDeliverablePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, CreatorDeliverable $deliverable): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, CreatorDeliverable $deliverable): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, CreatorDeliverable $deliverable): bool
    {
        return $user->hasPermission(Permission::ManageMarketing)
            && $deliverable->status === CreatorDeliverableStatus::Planned
            && $deliverable->reported_at === null
            && $deliverable->verified_at === null
            && ! $deliverable->drafts()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
