<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The consent ledger is append-only: records are added through the lead
 * page or intake, never edited or deleted.
 */
class ConsentRecordPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewLeads;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageLeads;
    }

    public function update(User $user, Model $model): bool
    {
        return false;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
