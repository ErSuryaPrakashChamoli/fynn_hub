<?php

namespace App\Services\Reports;

use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\TimeEntry;
use App\Services\Finance\TimeTracker;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * How each member's time went in a calendar month against what they can
 * give: capacity is their weekly hours spread over the month's weekdays
 * (public holidays and leave are not known to FynnHub), utilisation the
 * share of it logged as billable client work. A member limited to some
 * clients sees time on those clients only. Each member's row names their
 * department, and departments total the rows of their members.
 */
class UtilisationReport
{
    /**
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     * @return Collection<int, array{user_id: int, member: string, department: ?string, capacity_minutes: int, logged_minutes: int, client_minutes: int, billable_minutes: int, utilisation: ?float}>
     */
    public function forMonth(CarbonImmutable $month): Collection
    {
        $from = $month->startOfMonth();
        $until = $month->endOfMonth();
        $weekdays = $this->weekdays($from, $until);
        $visible = TenantContext::workspaceIds();

        $logged = TimeEntry::query()
            ->whereDate('worked_on', '>=', $from->toDateString())
            ->whereDate('worked_on', '<=', $until->toDateString())
            ->when($visible !== null, fn ($query) => $query->whereIn('workspace_id', $visible))
            ->selectRaw('user_id, SUM(minutes) as logged')
            ->selectRaw('SUM(CASE WHEN workspace_id IS NOT NULL THEN minutes ELSE 0 END) as client_time')
            ->selectRaw('SUM(CASE WHEN workspace_id IS NOT NULL AND billable = ? THEN minutes ELSE 0 END) as billable', [true])
            ->groupBy('user_id')
            ->toBase()
            ->get()
            ->keyBy('user_id');

        $members = Membership::query()
            ->with(['user', 'department'])
            ->where('organization_id', TenantContext::id())
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('is_active', true)->whereNotIn('role', [UserRole::Client->value, UserRole::Employee->value]))
                ->orWhereIn('user_id', $logged->keys()->all()))
            ->get();

        return $members
            ->map(function (Membership $membership) use ($logged, $weekdays): array {
                $time = $logged->get($membership->user_id);
                $weeklyHours = $membership->weekly_capacity_hours !== null ? (float) $membership->weekly_capacity_hours : TimeTracker::DefaultWeeklyHours;
                $capacity = (int) round($weeklyHours * 60 * $weekdays / 5);
                $billable = (int) ($time->billable ?? 0);

                return [
                    'user_id' => (int) $membership->user_id,
                    'member' => (string) $membership->user?->name,
                    'department' => $membership->department?->name,
                    'capacity_minutes' => $capacity,
                    'logged_minutes' => (int) ($time->logged ?? 0),
                    'client_minutes' => (int) ($time->client_time ?? 0),
                    'billable_minutes' => $billable,
                    'utilisation' => $capacity > 0 ? round($billable / $capacity * 100, 1) : null,
                ];
            })
            ->sortBy('member', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * The month per department, each figure the sum of its members' rows.
     * Members without a department are totalled last, under a null name.
     *
     * @param  Collection<int, array{department: ?string, capacity_minutes: int, logged_minutes: int, client_minutes: int, billable_minutes: int}>  $rows
     * @return Collection<int, array{department: ?string, members: int, capacity_minutes: int, logged_minutes: int, client_minutes: int, billable_minutes: int, utilisation: ?float}>
     */
    public function byDepartment(Collection $rows): Collection
    {
        return $rows
            ->groupBy(fn (array $row): string => (string) $row['department'])
            ->map(function (Collection $members): array {
                $capacity = (int) $members->sum('capacity_minutes');
                $billable = (int) $members->sum('billable_minutes');

                return [
                    'department' => $members->first()['department'],
                    'members' => $members->count(),
                    'capacity_minutes' => $capacity,
                    'logged_minutes' => (int) $members->sum('logged_minutes'),
                    'client_minutes' => (int) $members->sum('client_minutes'),
                    'billable_minutes' => $billable,
                    'utilisation' => $capacity > 0 ? round($billable / $capacity * 100, 1) : null,
                ];
            })
            ->sortBy(fn (array $row): array => [$row['department'] === null ? 1 : 0, mb_strtolower((string) $row['department'])])
            ->values();
    }

    private function weekdays(CarbonImmutable $from, CarbonImmutable $until): int
    {
        $count = 0;

        for ($day = $from->startOfDay(); $day->lte($until); $day = $day->addDay()) {
            if (! $day->isWeekend()) {
                $count++;
            }
        }

        return $count;
    }
}
