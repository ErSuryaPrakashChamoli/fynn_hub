<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Invitations are sent and revoked through MembershipManager, never edited
 * or deleted, so the history of who was invited stays.
 */
class InvitationPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageUsers;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageUsers;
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
