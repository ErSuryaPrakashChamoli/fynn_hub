<?php

namespace App\Services\Delivery;

use App\Enums\DeliverableStatus;
use App\Enums\Permission;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Models\ContentTask;
use App\Models\Deliverable;
use App\Models\Membership;
use App\Models\ProjectTask;
use App\Services\Finance\TimeTracker;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Each team member's planned work against their weekly capacity for the
 * weeks ahead (Monday to Sunday, this week first). Planned work is their
 * open deliverables, project tasks and content production tasks, counted in
 * the week they are due; overdue work counts in this week, work without a
 * due date apart. A deliverable without an estimate takes the standard
 * hours of its kind, a content task those of its kind; a project task
 * without an estimate counts as not estimated. A deliverable whose content
 * is split into production tasks is counted through those tasks. A member
 * is over-allocated when any week holds more than their capacity. Each row
 * names the member's department, and departments total their members' rows.
 */
class CapacityPlanner
{
    /**
     * @return array{weeks: list<CarbonImmutable>, rows: Collection<int, array{user_id: int, name: string, department: ?string, capacity: float, weeks: list<float>, unscheduled: float, not_estimated: int, over_allocated: bool}>, departments: Collection<int, array{department: ?string, members: int, capacity: float, weeks: list<float>, unscheduled: float, not_estimated: int, over_allocated: bool}>}
     */
    public function ahead(int $weeks = 4): array
    {
        $thisWeek = CarbonImmutable::today(TenantContext::timezone())->startOfWeek(CarbonImmutable::MONDAY);
        $starts = array_map(fn (int $index): CarbonImmutable => $thisWeek->addWeeks($index), range(0, $weeks - 1));
        $horizon = $thisWeek->addWeeks($weeks);

        $memberships = Membership::query()
            ->where('organization_id', TenantContext::id())
            ->where('is_active', true)
            ->where('role', '!=', UserRole::Client)
            ->with(['user', 'customRole', 'department'])
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->user !== null && $membership->user->is_active !== false
                && ($membership->grants(Permission::ViewDelivery) || $membership->grants(Permission::ViewContent)))
            ->keyBy('user_id');

        /** @var array<int, array{weeks: list<float>, unscheduled: float, not_estimated: int}> $load */
        $load = [];
        $add = function (int $userId, ?CarbonImmutable $due, ?float $hours) use (&$load, $starts, $thisWeek, $horizon): void {
            $load[$userId] ??= ['weeks' => array_fill(0, count($starts), 0.0), 'unscheduled' => 0.0, 'not_estimated' => 0];

            if ($hours === null) {
                $load[$userId]['not_estimated']++;

                return;
            }

            if ($due === null) {
                $load[$userId]['unscheduled'] += $hours;

                return;
            }

            if ($due->gte($horizon)) {
                return;
            }

            $index = $due->lt($thisWeek) ? 0 : (int) floor($thisWeek->diffInDays($due) / 7);
            $load[$userId]['weeks'][$index] += $hours;
        };
        $date = fn ($value): ?CarbonImmutable => $value === null ? null : CarbonImmutable::parse($value->toDateString(), TenantContext::timezone());

        $splitIntoTasks = ContentTask::query()
            ->join('content_items', 'content_items.id', '=', 'content_tasks.content_item_id')
            ->whereNotNull('content_items.deliverable_id')
            ->distinct()
            ->pluck('content_items.deliverable_id')
            ->all();

        Deliverable::query()
            ->whereIn('status', DeliverableStatus::outstanding())
            ->whereNotNull('assigned_to_user_id')
            ->whereNotIn('id', $splitIntoTasks)
            ->get(['id', 'kind', 'assigned_to_user_id', 'due_on', 'estimated_hours'])
            ->each(fn (Deliverable $deliverable) => $add(
                (int) $deliverable->assigned_to_user_id,
                $date($deliverable->due_on),
                $deliverable->estimated_hours !== null ? (float) $deliverable->estimated_hours : (float) config('fynnhub.delivery.standard_hours.'.$deliverable->kind->value, 2),
            ));

        ProjectTask::query()
            ->whereIn('status', TaskStatus::openStatuses())
            ->whereNotNull('assignee_user_id')
            ->get(['id', 'assignee_user_id', 'due_on', 'estimated_hours'])
            ->each(fn (ProjectTask $task) => $add((int) $task->assignee_user_id, $date($task->due_on), $task->estimated_hours === null ? null : (float) $task->estimated_hours));

        ContentTask::query()
            ->whereIn('status', TaskStatus::openStatuses())
            ->whereNotNull('assignee_user_id')
            ->get(['id', 'kind', 'assignee_user_id', 'due_on', 'estimated_hours'])
            ->each(fn (ContentTask $task) => $add(
                (int) $task->assignee_user_id,
                $date($task->due_on),
                $task->estimated_hours !== null ? (float) $task->estimated_hours : (float) config('fynnhub.delivery.content_task_standard_hours.'.$task->kind->value, 2),
            ));

        $rows = $memberships
            ->map(function (Membership $membership) use ($load, $starts): array {
                $capacity = $membership->weekly_capacity_hours !== null ? (float) $membership->weekly_capacity_hours : (float) TimeTracker::DefaultWeeklyHours;
                $mine = $load[$membership->user_id] ?? ['weeks' => array_fill(0, count($starts), 0.0), 'unscheduled' => 0.0, 'not_estimated' => 0];
                $weeks = array_map(fn (float $hours): float => round($hours, 2), $mine['weeks']);

                return [
                    'user_id' => (int) $membership->user_id,
                    'name' => (string) $membership->user?->name,
                    'department' => $membership->department?->name,
                    'capacity' => $capacity,
                    'weeks' => $weeks,
                    'unscheduled' => round($mine['unscheduled'], 2),
                    'not_estimated' => $mine['not_estimated'],
                    'over_allocated' => collect($weeks)->contains(fn (float $hours): bool => $hours > $capacity),
                ];
            })
            ->sortBy(fn (array $row): array => [$row['over_allocated'] ? 0 : 1, -array_sum($row['weeks']), $row['name']])
            ->values();

        return ['weeks' => $starts, 'rows' => $rows, 'departments' => $this->byDepartment($rows, count($starts))];
    }

    /**
     * Each department's workload: the sum of its members' capacity and
     * planned hours, week by week. A department is over-allocated when a
     * week holds more than its members can give together. Members without
     * a department are totalled last, under a null name.
     *
     * @param  Collection<int, array{department: ?string, capacity: float, weeks: list<float>, unscheduled: float, not_estimated: int}>  $rows
     * @return Collection<int, array{department: ?string, members: int, capacity: float, weeks: list<float>, unscheduled: float, not_estimated: int, over_allocated: bool}>
     */
    private function byDepartment(Collection $rows, int $weeks): Collection
    {
        return $rows
            ->groupBy(fn (array $row): string => (string) $row['department'])
            ->map(function (Collection $members) use ($weeks): array {
                $capacity = (float) $members->sum('capacity');
                $load = array_map(fn (int $index): float => round((float) $members->sum(fn (array $row): float => $row['weeks'][$index]), 2), range(0, $weeks - 1));

                return [
                    'department' => $members->first()['department'],
                    'members' => $members->count(),
                    'capacity' => $capacity,
                    'weeks' => $load,
                    'unscheduled' => round((float) $members->sum('unscheduled'), 2),
                    'not_estimated' => (int) $members->sum('not_estimated'),
                    'over_allocated' => collect($load)->contains(fn (float $hours): bool => $hours > $capacity),
                ];
            })
            ->sortBy(fn (array $row): array => [$row['department'] === null ? 1 : 0, mb_strtolower((string) $row['department'])])
            ->values();
    }
}
