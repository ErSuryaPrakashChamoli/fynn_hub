<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ReportSchedule;
use App\Models\User;

/**
 * Sending reports by email takes data out of FynnHub, like an export: only
 * members who may export reports see and manage schedules.
 */
class ReportSchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ExportReports);
    }

    public function view(User $user, ReportSchedule $schedule): bool
    {
        return $user->hasPermission(Permission::ExportReports);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ExportReports);
    }

    public function update(User $user, ReportSchedule $schedule): bool
    {
        return $user->hasPermission(Permission::ExportReports);
    }

    public function delete(User $user, ReportSchedule $schedule): bool
    {
        return $user->hasPermission(Permission::ExportReports);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
