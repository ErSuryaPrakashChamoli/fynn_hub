<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Publication;
use App\Models\User;

/**
 * Posts are created by scheduling approved content, then confirmed,
 * cancelled or retried by the social team. They are never deleted.
 */
class PublicationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewContent);
    }

    public function view(User $user, Publication $publication): bool
    {
        return $user->hasPermission(Permission::ViewContent);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Publication $publication): bool
    {
        return $user->hasPermission(Permission::ManageSocial);
    }

    public function delete(User $user, Publication $publication): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
