<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\DltEntity;
use App\Models\MessageTemplate;
use App\Models\User;

/**
 * An entity whose headers carry templates stays: switch its headers off
 * instead.
 */
class DltEntityPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, DltEntity $entity): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, DltEntity $entity): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, DltEntity $entity): bool
    {
        return $user->hasPermission(Permission::ManageMarketing)
            && ! MessageTemplate::query()->whereIn('sms_header_id', $entity->headers()->select('id'))->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
