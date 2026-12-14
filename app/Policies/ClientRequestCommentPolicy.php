<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/**
 * Comments are added through ClientRequestDesk and never edited or deleted,
 * so the conversation stays a faithful record.
 */
class ClientRequestCommentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewClients) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageRequests) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function update(User $user): bool
    {
        return false;
    }

    public function delete(User $user): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
