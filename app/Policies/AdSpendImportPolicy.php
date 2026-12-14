<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\AdSpendImport;
use App\Models\User;

/**
 * Spend imports are kept as the provenance of the figures they wrote.
 */
class AdSpendImportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, AdSpendImport $import): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, AdSpendImport $import): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, AdSpendImport $import): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
