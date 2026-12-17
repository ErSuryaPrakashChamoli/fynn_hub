<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Those who see marketing see where a client's conversions are reported;
 * only those who manage integrations connect a destination, since that
 * stores its secret, and they see the destinations too. Deleting is not
 * offered: a destination is switched off, so its sent conversions keep
 * their history.
 */
class ConversionDestinationPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewMarketing;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageIntegrations;
    }

    /**
     * Integration administrators see the destinations they connect.
     */
    public function viewAny(User $user): bool
    {
        return parent::viewAny($user) || $user->hasPermission(Permission::ManageIntegrations);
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
