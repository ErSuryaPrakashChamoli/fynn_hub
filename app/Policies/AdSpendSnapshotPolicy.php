<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\AdSpendSnapshot;
use App\Models\User;

/**
 * Spend figures are written only by imports and API syncs.
 */
class AdSpendSnapshotPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, AdSpendSnapshot $snapshot): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AdSpendSnapshot $snapshot): bool
    {
        return false;
    }

    public function delete(User $user, AdSpendSnapshot $snapshot): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
