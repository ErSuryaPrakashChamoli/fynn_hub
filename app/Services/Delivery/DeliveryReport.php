<?php

namespace App\Services\Delivery;

use App\Enums\DeliverableStatus;
use App\Models\Deliverable;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Delivery figures for a month: what each client was promised (the active
 * agreements' commitments), what was planned, where the work is, what was
 * delivered (approved or published), what is overdue and what remains.
 * Limited to the member's visible workspaces like every workspace-owned
 * query.
 */
class DeliveryReport
{
    /**
     * @return Collection<int, array{workspace_id: int, workspace: string, committed: int, planned: int, in_progress: int, awaiting_approval: int, delivered: int, overdue: int, remaining: int}>
     */
    public function byClient(CarbonInterface $month, ?int $workspaceId = null): Collection
    {
        $month = CarbonImmutable::parse($month)->startOfMonth();

        $committed = ServiceAgreement::query()
            ->activeIn($month)
            ->when($workspaceId !== null, fn ($query) => $query->where('workspace_id', $workspaceId))
            ->get(['id', 'workspace_id', 'commitments', 'status', 'starts_on', 'ends_on'])
            ->groupBy('workspace_id')
            ->map(fn (Collection $agreements): int => $agreements->sum(fn (ServiceAgreement $agreement): int => array_sum($agreement->committedQuantities())));

        $deliverables = Deliverable::query()
            ->whereDate('period_start', $month->toDateString())
            ->when($workspaceId !== null, fn ($query) => $query->where('workspace_id', $workspaceId))
            ->get(['id', 'workspace_id', 'status', 'due_on'])
            ->groupBy('workspace_id');

        $workspaceIds = $committed->keys()->merge($deliverables->keys())->unique()->values();
        $names = Workspace::query()->whereKey($workspaceIds)->pluck('name', 'id');

        return $workspaceIds
            ->map(function (int $id) use ($committed, $deliverables, $names): array {
                $items = $deliverables->get($id, collect());
                $delivered = $items->filter(fn (Deliverable $item): bool => $item->status->isDelivered())->count();
                $promised = (int) $committed->get($id, 0);

                return [
                    'workspace_id' => $id,
                    'workspace' => (string) $names->get($id, '—'),
                    'committed' => $promised,
                    'planned' => $items->reject(fn (Deliverable $item): bool => $item->status === DeliverableStatus::Cancelled)->count(),
                    'in_progress' => $items->filter(fn (Deliverable $item): bool => in_array($item->status, [DeliverableStatus::Assigned, DeliverableStatus::InProgress], true))->count(),
                    'awaiting_approval' => $items->where('status', DeliverableStatus::Completed)->count(),
                    'delivered' => $delivered,
                    'overdue' => $items->filter(fn (Deliverable $item): bool => $item->isOverdue())->count(),
                    'remaining' => max(0, $promised - $delivered),
                ];
            })
            ->sortBy('workspace')
            ->values();
    }

    /**
     * One client's month: the figures of byClient() for that workspace.
     *
     * @return array{committed: int, planned: int, in_progress: int, awaiting_approval: int, delivered: int, overdue: int, remaining: int}
     */
    public function forClient(Workspace $workspace, CarbonInterface $month): array
    {
        $row = $this->byClient($month, $workspace->getKey())->first();

        return [
            'committed' => $row['committed'] ?? 0,
            'planned' => $row['planned'] ?? 0,
            'in_progress' => $row['in_progress'] ?? 0,
            'awaiting_approval' => $row['awaiting_approval'] ?? 0,
            'delivered' => $row['delivered'] ?? 0,
            'overdue' => $row['overdue'] ?? 0,
            'remaining' => $row['remaining'] ?? 0,
        ];
    }

    /**
     * Each team member's outstanding work, overdue work and work due within
     * the next seven days, across all months.
     *
     * @return Collection<int, array{user_id: int, name: string, open: int, overdue: int, due_soon: int}>
     */
    public function workload(): Collection
    {
        $open = Deliverable::query()
            ->whereNotNull('assigned_to_user_id')
            ->whereIn('status', DeliverableStatus::outstanding())
            ->get(['id', 'assigned_to_user_id', 'status', 'due_on'])
            ->groupBy('assigned_to_user_id');

        $names = User::query()->whereKey($open->keys())->pluck('name', 'id');

        return $open
            ->map(fn (Collection $items, int $userId): array => [
                'user_id' => $userId,
                'name' => (string) $names->get($userId, '—'),
                'open' => $items->count(),
                'overdue' => $items->filter(fn (Deliverable $item): bool => $item->isOverdue())->count(),
                'due_soon' => $items->filter(fn (Deliverable $item): bool => $item->due_on !== null && $item->due_on->betweenIncluded(today(), today()->addDays(7)))->count(),
            ])
            ->sortByDesc('open')
            ->values();
    }
}
