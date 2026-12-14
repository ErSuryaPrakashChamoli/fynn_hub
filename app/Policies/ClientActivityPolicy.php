<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ClientActivity;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The agency's internal log of client and prospect communications. Client
 * users never see it.
 */
class ClientActivityPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewClients) || $user->hasPermission(Permission::ManageProspects);
    }

    public function view(User $user, Model $model): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageClients) || $user->hasPermission(Permission::ManageProspects);
    }

    public function update(User $user, ClientActivity $activity): bool
    {
        return $this->manages($user, $activity);
    }

    public function delete(User $user, ClientActivity $activity): bool
    {
        return $this->manages($user, $activity);
    }

    private function manages(User $user, ClientActivity $activity): bool
    {
        return $activity->workspace_id !== null
            ? $user->hasPermission(Permission::ManageClients)
            : $user->hasPermission(Permission::ManageProspects);
    }
}
