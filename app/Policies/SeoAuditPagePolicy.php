<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SeoAuditPage;
use App\Models\User;

/**
 * Pages are written only by the site auditor.
 */
class SeoAuditPagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, SeoAuditPage $page): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, SeoAuditPage $page): bool
    {
        return false;
    }

    public function delete(User $user, SeoAuditPage $page): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
