<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ReportSchedule;
use App\Models\User;

/**
 * Sending reports by email takes data out of FynnHub, like an export: only
 * staff who may export reports see and manage schedules. Client users are
 * left out: schedules belong to the organization and list its members as
 * recipients, though staff may send one to a client user, who receives
 * only their own clients' figures.
 */
class ReportSchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->manages($user);
    }

    public function view(User $user, ReportSchedule $schedule): bool
    {
        return $this->manages($user);
    }

    public function create(User $user): bool
    {
        return $this->manages($user);
    }

    public function update(User $user, ReportSchedule $schedule): bool
    {
        return $this->manages($user);
    }

    public function delete(User $user, ReportSchedule $schedule): bool
    {
        return $this->manages($user);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function manages(User $user): bool
    {
        return $user->hasPermission(Permission::ExportReports) && $user->hasPermission(Permission::ViewClients);
    }
}
