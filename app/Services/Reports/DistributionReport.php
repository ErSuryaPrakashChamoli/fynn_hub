<?php

namespace App\Services\Reports;

use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\PoolEntryStatus;
use App\Models\DistributionDecision;
use App\Models\Lead;
use App\Models\LeadPoolEntry;
use App\Models\LmsEmployee;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * How leads were routed in a period: the routing decisions made by
 * strategy and what became of them, each employee's requested, confirmed
 * and refused assignments and pool claims, and how pools fared. A member
 * limited to some clients sees only their leads' decisions.
 */
class DistributionReport
{
    /**
     * Decisions made in the period, per strategy and outcome.
     *
     * @return Collection<int, array{strategy: string, total: int, outcomes: array<string, int>}>
     */
    public function byStrategy(ReportFilters $filters): Collection
    {
        return $this->ofVisibleLeads(DistributionDecision::query())
            ->whereBetween('decided_at', $filters->between())
            ->selectRaw('strategy, outcome, COUNT(*) as total')
            ->groupBy('strategy', 'outcome')
            ->toBase()
            ->get()
            ->groupBy('strategy')
            ->map(fn (Collection $rows, string $strategy): array => [
                'strategy' => DistributionStrategy::tryFrom($strategy)?->getLabel() ?? $strategy,
                'total' => (int) $rows->sum('total'),
                'outcomes' => $rows->mapWithKeys(fn (object $row): array => [(string) $row->outcome => (int) $row->total])->all(),
            ])
            ->sortByDesc('total')
            ->values();
    }

    /**
     * Per employee: assignments FynnHub asked the LMS for in the period and
     * what the LMS answered, and leads claimed from a pool in the period.
     * The confirmation rate is confirmed out of those the LMS answered.
     *
     * @return Collection<int, array{employee: string, requested: int, confirmed: int, refused: int, reassigned: int, waiting: int, confirmation_rate: ?float, claims: int}>
     */
    public function byEmployee(ReportFilters $filters): Collection
    {
        $decisions = $this->ofVisibleLeads(DistributionDecision::query())
            ->whereBetween('decided_at', $filters->between())
            ->whereNotNull('requested_lms_employee_id')
            ->selectRaw('requested_lms_employee_id as employee, outcome, COUNT(*) as total, MAX(requested_employee_name) as name')
            ->groupBy('requested_lms_employee_id', 'outcome')
            ->toBase()
            ->get()
            ->groupBy('employee');
        $claims = $this->ofVisibleLeads(LeadPoolEntry::query())
            ->whereBetween('claimed_at', $filters->between())
            ->whereNotNull('claimed_by_lms_employee_id')
            ->selectRaw('claimed_by_lms_employee_id as employee, COUNT(*) as total')
            ->groupBy('claimed_by_lms_employee_id')
            ->toBase()
            ->pluck('total', 'employee');
        $ids = $decisions->keys()->merge($claims->keys())->map(fn (mixed $id): string => (string) $id)->unique();
        $names = LmsEmployee::query()->whereIn('lms_employee_id', $ids->all())->pluck('name', 'lms_employee_id');

        return $ids
            ->map(function (string $id) use ($decisions, $claims, $names): array {
                $rows = collect($decisions->get($id, []));
                $count = fn (DecisionOutcome ...$outcomes): int => (int) $rows->whereIn('outcome', array_map(fn (DecisionOutcome $outcome): string => $outcome->value, $outcomes))->sum('total');
                $confirmed = $count(DecisionOutcome::Confirmed);
                $answered = $confirmed + $count(DecisionOutcome::Rejected, DecisionOutcome::Overridden);

                return [
                    'employee' => (string) ($names->get($id) ?? $rows->first()?->name ?? $id),
                    'requested' => (int) $rows->sum('total'),
                    'confirmed' => $confirmed,
                    'refused' => $count(DecisionOutcome::Rejected),
                    'reassigned' => $count(DecisionOutcome::Overridden),
                    'waiting' => $count(DecisionOutcome::Requested, DecisionOutcome::Claimed),
                    'confirmation_rate' => $answered === 0 ? null : round($confirmed / $answered * 100, 1),
                    'claims' => (int) $claims->get($id, 0),
                ];
            })
            ->sortByDesc(fn (array $row): int => $row['requested'] + $row['claims'])
            ->values();
    }

    /**
     * Pool entries opened in the period by where they stand, and the median
     * minutes from opening to claim.
     *
     * @return array{opened: int, claimed: int, expired: int, withdrawn: int, open: int, claim_rate: ?float, median_minutes_to_claim: ?float}
     */
    public function pools(ReportFilters $filters): array
    {
        $entries = $this->ofVisibleLeads(LeadPoolEntry::query())
            ->whereBetween('opened_at', $filters->between())
            ->get(['id', 'status', 'opened_at', 'claimed_at']);
        $claimed = $entries->where('status', PoolEntryStatus::Claimed);
        $closed = $entries->reject(fn (LeadPoolEntry $entry): bool => $entry->status === PoolEntryStatus::Open)->count();
        $minutes = $claimed->filter(fn (LeadPoolEntry $entry): bool => $entry->claimed_at !== null)
            ->map(fn (LeadPoolEntry $entry): float => $entry->opened_at->diffInSeconds($entry->claimed_at) / 60)
            ->sort()
            ->values();

        return [
            'opened' => $entries->count(),
            'claimed' => $claimed->count(),
            'expired' => $entries->where('status', PoolEntryStatus::Expired)->count(),
            'withdrawn' => $entries->where('status', PoolEntryStatus::Withdrawn)->count(),
            'open' => $entries->where('status', PoolEntryStatus::Open)->count(),
            'claim_rate' => $closed === 0 ? null : round($claimed->count() / $closed * 100, 1),
            'median_minutes_to_claim' => $minutes->isEmpty() ? null : round((float) $minutes->median(), 1),
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function ofVisibleLeads(Builder $query): Builder
    {
        return $query->when(TenantContext::workspaceIds() !== null, fn (Builder $query): Builder => $query->whereIn('lead_id', Lead::query()->select('id')));
    }
}
