<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * The suppression list covers every client's campaigns, so only a member
 * who sees every client may email an address again. Suppressions are never
 * edited or deleted: lifting one keeps the record.
 */
class EmailSuppressionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, EmailSuppression $suppression): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    /**
     * Add an address by hand, or read a provider's bounce file.
     */
    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    /**
     * Email the address again.
     */
    public function lift(User $user, EmailSuppression $suppression): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && TenantContext::workspaceIds() === null && $suppression->isActive();
    }

    public function update(User $user, EmailSuppression $suppression): bool
    {
        return false;
    }

    public function delete(User $user, EmailSuppression $suppression): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
