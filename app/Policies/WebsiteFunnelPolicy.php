<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use App\Models\WebsiteFunnel;

/**
 * A funnel is only a lens on the events: it can be changed or removed.
 */
class WebsiteFunnelPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, WebsiteFunnel $funnel): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, WebsiteFunnel $funnel): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, WebsiteFunnel $funnel): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
