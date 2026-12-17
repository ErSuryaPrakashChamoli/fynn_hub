<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Only those who manage integrations see and connect Google accounts.
 * Connecting happens through Google's consent screen, not a form, and a
 * connection is disconnected rather than deleted, so destinations that
 * used it keep their history.
 */
class GoogleConnectionPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ManageIntegrations;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageIntegrations;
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
