<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Those who see marketing see which numbers a client sends from; only
 * those who manage integrations connect a number, since that stores its
 * access token, and they see the numbers too. Deleting is not offered: a
 * number is switched off, so the messages sent from it keep their sender.
 */
class WhatsAppNumberPolicy extends PermissionPolicy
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
     * Integration administrators see the numbers they connect.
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
