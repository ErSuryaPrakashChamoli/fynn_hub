<?php

namespace App\Services\Reports;

use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\PoolEntryStatus;
use App\Models\DistributionDecision;
use App\Models\Lead;
use App\Models\LeadPoolEntry;
use App\Models\LmsEmployee;
use App\Services\Distribution\AssignmentCandidate;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * How leads were routed in a period: the routing decisions made by
 * strategy and what became of them; per employee the assignments
 * requested, confirmed and refused, how long confirmation took, pool
 * claims, their capacity in the lists the LMS gave when leads were routed
 * and how far the leads they hold got; and how pools fared. A member
 * limited to some clients sees only their leads.
 */
class DistributionReport
{
    /**
     * The most recent routing decisions whose lists of employees are read
     * for capacity in one period.
     */
    public const int MaxCapacityLists = 5000;

    public function __construct(private LeadReport $leads) {}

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
     * what the LMS answered, the median minutes from the request to the
     * LMS's confirmation, and leads claimed from a pool in the period. The
     * confirmation rate is confirmed out of those the LMS answered.
     *
     * @return Collection<int, array{employee: string, requested: int, confirmed: int, refused: int, reassigned: int, waiting: int, confirmation_rate: ?float, median_minutes_to_confirm: ?float, claims: int}>
     */
    public function byEmployee(ReportFilters $filters): Collection
    {
        $key = fn (object $row): string => LmsEmployee::key((int) $row->lms_scope, (string) $row->employee);
        $decisions = $this->ofVisibleLeads(DistributionDecision::query())
            ->whereBetween('decided_at', $filters->between())
            ->whereNotNull('requested_lms_employee_id')
            ->join('leads', 'leads.id', '=', 'distribution_decisions.lead_id')
            ->selectRaw('leads.lms_scope as lms_scope, requested_lms_employee_id as employee, outcome, COUNT(*) as total, MAX(requested_employee_name) as name')
            ->groupBy('leads.lms_scope', 'requested_lms_employee_id', 'outcome')
            ->toBase()
            ->get()
            ->groupBy($key);
        $claims = $this->ofVisibleLeads(LeadPoolEntry::query())
            ->whereBetween('claimed_at', $filters->between())
            ->whereNotNull('claimed_by_lms_employee_id')
            ->join('leads', 'leads.id', '=', 'lead_pool_entries.lead_id')
            ->selectRaw('leads.lms_scope as lms_scope, claimed_by_lms_employee_id as employee, COUNT(*) as total')
            ->groupBy('leads.lms_scope', 'claimed_by_lms_employee_id')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [$key($row) => (int) $row->total]);
        $confirmations = $this->ofVisibleLeads(DistributionDecision::query())
            ->whereBetween('decided_at', $filters->between())
            ->where('outcome', DecisionOutcome::Confirmed)
            ->whereNotNull('requested_lms_employee_id')
            ->whereNotNull('resolved_at')
            ->join('leads', 'leads.id', '=', 'distribution_decisions.lead_id')
            ->toBase()
            ->get(['leads.lms_scope', 'requested_lms_employee_id as employee', 'decided_at', 'resolved_at'])
            ->groupBy($key)
            ->map(fn (Collection $rows): float => round((float) $rows->map(fn (object $row): float => (strtotime((string) $row->resolved_at) - strtotime((string) $row->decided_at)) / 60)->median(), 1));
        $ids = $decisions->keys()->merge($claims->keys())->unique();
        $names = LmsEmployee::namesByKey($ids);

        return $ids
            ->map(function (string $id) use ($decisions, $claims, $confirmations, $names): array {
                $rows = collect($decisions->get($id, []));
                $count = fn (DecisionOutcome ...$outcomes): int => (int) $rows->whereIn('outcome', array_map(fn (DecisionOutcome $outcome): string => $outcome->value, $outcomes))->sum('total');
                $confirmed = $count(DecisionOutcome::Confirmed);
                $answered = $confirmed + $count(DecisionOutcome::Rejected, DecisionOutcome::Overridden);

                return [
                    'employee' => (string) ($names[$id] ?? $rows->first()?->name ?? Str::after($id, ':')),
                    'requested' => (int) $rows->sum('total'),
                    'confirmed' => $confirmed,
                    'refused' => $count(DecisionOutcome::Rejected),
                    'reassigned' => $count(DecisionOutcome::Overridden),
                    'waiting' => $count(DecisionOutcome::Requested, DecisionOutcome::Claimed),
                    'confirmation_rate' => $answered === 0 ? null : round($confirmed / $answered * 100, 1),
                    'median_minutes_to_confirm' => $confirmations->get($id),
                    'claims' => (int) $claims->get($id, 0),
                ];
            })
            ->sortByDesc(fn (array $row): int => $row['requested'] + $row['claims'])
            ->values();
    }

    /**
     * Per employee, from the lists of employees the LMS gave when leads were
     * routed in the period (the most recent 5,000 decisions): how often the
     * employee was listed and how often without room (away, or at the
     * active-lead or daily limit), the average share of active-lead
     * capacity in use when a limit was set, and the last figures reported.
     *
     * @return array{rows: Collection<int, array{employee: string, listed: int, without_room: int, without_room_rate: float, average_use: ?float, active_leads: int, max_active_leads: ?int, assigned_today: int, daily_limit: ?int, reported_at: CarbonImmutable}>, decisions: int, capped: bool}
     */
    public function capacity(ReportFilters $filters): array
    {
        $decisions = $this->ofVisibleLeads(DistributionDecision::query())
            ->whereBetween('decided_at', $filters->between())
            ->whereNotNull('candidates')
            ->orderByDesc('decided_at')
            ->orderByDesc('distribution_decisions.id')
            ->limit(self::MaxCapacityLists + 1)
            ->join('leads', 'leads.id', '=', 'distribution_decisions.lead_id')
            ->toBase()
            ->get(['leads.lms_scope', 'decided_at', 'candidates']);
        $employees = [];

        foreach ($decisions->take(self::MaxCapacityLists) as $decision) {
            foreach ((array) json_decode((string) $decision->candidates, true) as $entry) {
                $candidate = is_array($entry) ? AssignmentCandidate::fromArray($entry) : null;

                if ($candidate === null) {
                    continue;
                }

                $id = LmsEmployee::key((int) $decision->lms_scope, $candidate->lmsEmployeeId);
                $employees[$id] ??= ['latest' => $candidate, 'reported_at' => (string) $decision->decided_at, 'listed' => 0, 'without_room' => 0, 'uses' => []];
                $employees[$id]['listed']++;
                $employees[$id]['without_room'] += $candidate->hasCapacity() ? 0 : 1;

                if ($candidate->maxActiveLeads !== null && $candidate->maxActiveLeads > 0) {
                    $employees[$id]['uses'][] = $candidate->activeLeads / $candidate->maxActiveLeads;
                }
            }
        }

        $names = LmsEmployee::namesByKey(array_keys($employees));
        $rows = collect($employees)
            ->map(fn (array $row, string $id): array => [
                'employee' => (string) ($names[$id] ?? $row['latest']->name),
                'listed' => $row['listed'],
                'without_room' => $row['without_room'],
                'without_room_rate' => round($row['without_room'] / $row['listed'] * 100, 1),
                'average_use' => $row['uses'] === [] ? null : round(array_sum($row['uses']) / count($row['uses']) * 100, 1),
                'active_leads' => $row['latest']->activeLeads,
                'max_active_leads' => $row['latest']->maxActiveLeads,
                'assigned_today' => $row['latest']->assignedToday,
                'daily_limit' => $row['latest']->dailyLimit,
                'reported_at' => CarbonImmutable::parse($row['reported_at'], 'UTC')->setTimezone(TenantContext::timezone()),
            ])
            ->sortBy([['listed', 'desc'], ['employee', 'asc']])
            ->values();

        return ['rows' => $rows, 'decisions' => min($decisions->count(), self::MaxCapacityLists), 'capped' => $decisions->count() > self::MaxCapacityLists];
    }

    /**
     * Leads received in the period, per employee the LMS has them with now
     * (as the weighted draw judges performance), and how far they got:
     * qualified or later, approved or later, disbursed and the amount, or
     * dropped as not interested or not eligible.
     *
     * @return Collection<int, array{employee: string, leads: int, qualified: int, approved: int, disbursed: int, disbursed_amount: float, lost: int, disbursal_rate: float}>
     */
    public function salesOutcomes(ReportFilters $filters): Collection
    {
        $from = fn (LmsMilestone $first): string => "'".implode("','", array_map(
            fn (LmsMilestone $milestone): string => $milestone->value,
            array_filter(LmsMilestone::cases(), fn (LmsMilestone $milestone): bool => $milestone->rank() >= $first->rank()),
        ))."'";
        $disbursed = "leads.lms_milestone = '".LmsMilestone::Disbursed->value."'";
        $rows = $this->leads->leads($filters)
            ->join('lead_lms_states', 'lead_lms_states.lead_id', '=', 'leads.id')
            ->whereNotNull('lead_lms_states.assignee_lms_id')
            ->selectRaw(implode(', ', [
                'leads.lms_scope as lms_scope',
                'lead_lms_states.assignee_lms_id as employee',
                'MAX(lead_lms_states.assignee_name) as name',
                'COUNT(*) as leads',
                'SUM(CASE WHEN leads.lms_milestone IN ('.$from(LmsMilestone::Qualified).') THEN 1 ELSE 0 END) as qualified',
                'SUM(CASE WHEN leads.lms_milestone IN ('.$from(LmsMilestone::Approved).') THEN 1 ELSE 0 END) as approved',
                "SUM(CASE WHEN {$disbursed} THEN 1 ELSE 0 END) as disbursed",
                "SUM(CASE WHEN {$disbursed} THEN COALESCE(lead_lms_states.disbursed_amount, 0) ELSE 0 END) as disbursed_amount",
                "SUM(CASE WHEN leads.lms_outcome IN ('".LmsOutcome::NotInterested->value."', '".LmsOutcome::NotEligible->value."') THEN 1 ELSE 0 END) as lost",
            ]))
            ->groupBy('leads.lms_scope', 'lead_lms_states.assignee_lms_id')
            ->toBase()
            ->get();
        $key = fn (object $row): string => LmsEmployee::key((int) $row->lms_scope, (string) $row->employee);
        $names = LmsEmployee::namesByKey($rows->map($key));

        return $rows
            ->map(fn (object $row): array => [
                'employee' => (string) ($names[$key($row)] ?? $row->name ?? $row->employee),
                'leads' => (int) $row->leads,
                'qualified' => (int) $row->qualified,
                'approved' => (int) $row->approved,
                'disbursed' => (int) $row->disbursed,
                'disbursed_amount' => round((float) $row->disbursed_amount, 2),
                'lost' => (int) $row->lost,
                'disbursal_rate' => round((int) $row->disbursed / (int) $row->leads * 100, 1),
            ])
            ->sortBy([['leads', 'desc'], ['employee', 'asc']])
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
