<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\CreatorAudienceReport;
use App\Models\User;

/**
 * Audience figures are a record: kept as entered, never changed or removed.
 */
class CreatorAudienceReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, CreatorAudienceReport $report): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, CreatorAudienceReport $report): bool
    {
        return false;
    }

    public function delete(User $user, CreatorAudienceReport $report): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
