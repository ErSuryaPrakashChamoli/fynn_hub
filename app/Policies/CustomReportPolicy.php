<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\CustomReport;
use App\Models\User;

/**
 * Custom reports belong to the organization: staff who see reports open
 * them, each seeing only the leads of the clients they may see; staff who
 * may export reports build, change and delete them. Client users are left
 * out, as from scheduled reports. One that a schedule sends is not
 * deleted.
 */
class CustomReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->sees($user);
    }

    public function view(User $user, CustomReport $report): bool
    {
        return $this->sees($user);
    }

    public function create(User $user): bool
    {
        return $this->manages($user);
    }

    public function update(User $user, CustomReport $report): bool
    {
        return $this->manages($user);
    }

    public function delete(User $user, CustomReport $report): bool
    {
        return $this->manages($user) && ! $report->schedules()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function sees(User $user): bool
    {
        return $user->hasPermission(Permission::ViewReports) && $user->hasPermission(Permission::ViewClients);
    }

    private function manages(User $user): bool
    {
        return $user->hasPermission(Permission::ExportReports) && $user->hasPermission(Permission::ViewClients);
    }
}
