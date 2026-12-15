<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\SeoAudit;
use App\Models\User;

/**
 * Site audits are started by the SEO team and kept as a record.
 */
class SeoAuditPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, SeoAudit $audit): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, SeoAudit $audit): bool
    {
        return false;
    }

    public function delete(User $user, SeoAudit $audit): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
