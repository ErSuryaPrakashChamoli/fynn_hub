<?php

namespace App\Services\Reports;

use App\Enums\AgreementStatus;
use App\Enums\DistributionStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReviewStatus;
use App\Models\ClientRequest;
use App\Models\Deliverable;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Project;
use App\Models\ServiceAgreement;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Delivery\DeliveryReport;
use App\Services\Finance\ClientStatement;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The agency at a glance, over the clients the member can see: how many
 * clients stayed over a year, what each owes and how late (the ageing of
 * their statements), how long leads have waited for an outcome, how
 * delivery is holding up, and the time agreed for each client against the
 * time logged on them.
 */
class AgencyOverviewReport
{
    /**
     * Lead age buckets, in order, by days since the lead was received.
     *
     * @var array<string, string>
     */
    public const array LeadAges = [
        'days_0_7' => '0–7 days',
        'days_8_30' => '8–30 days',
        'days_31_90' => '31–90 days',
        'over_90' => 'Over 90 days',
    ];

    public function __construct(
        private ClientStatement $statements,
        private DeliveryReport $delivery,
    ) {}

    /**
     * Clients with an agreement in force at the start of the twelve months
     * ending with the given month and at its end (today, for the current
     * month). An agreement is in force from its start date to its end date
     * unless it is still a draft; a paused agreement keeps the client.
     * Retained clients are in force at both ends, lost ones only at the
     * start, won ones only at the end.
     *
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     * @return array{from: CarbonImmutable, until: CarbonImmutable, at_start: int, at_end: int, retained: int, rate: ?float, won: list<string>, lost: list<string>}
     */
    public function retention(CarbonImmutable $month): array
    {
        $from = $month->startOfMonth()->subMonths(11);
        $until = $month->endOfMonth()->startOfDay()->min(CarbonImmutable::today(TenantContext::timezone()));
        $names = $this->clients();
        $atStart = $this->inForceOn($from)->intersect($names->keys());
        $atEnd = $this->inForceOn($until)->intersect($names->keys());
        $retained = $atStart->intersect($atEnd);
        $listed = fn (Collection $ids): array => $ids->map(fn (int $id): string => (string) $names->get($id))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return [
            'from' => $from,
            'until' => $until,
            'at_start' => $atStart->count(),
            'at_end' => $atEnd->count(),
            'retained' => $retained->count(),
            'rate' => $atStart->isEmpty() ? null : round($retained->count() / $atStart->count() * 100, 1),
            'won' => $listed($atEnd->diff($atStart)),
            'lost' => $listed($atStart->diff($atEnd)),
        ];
    }

    /**
     * What each client owes today, per currency, aged exactly as on their
     * statement; clients who owe nothing and are not in credit are left
     * out. Totals are per currency.
     *
     * @return array{rows: Collection<int, array{workspace_id: int, workspace: string, currency: string, balance: float, ageing: array<string, float>}>, totals: array<string, array{balance: float, ageing: array<string, float>}>}
     */
    public function receivables(): array
    {
        $today = CarbonImmutable::today(TenantContext::timezone());
        $names = $this->clients();
        $workspaces = Workspace::query()->whereKey($names->keys())->get()->keyBy('id');

        $rows = Invoice::query()
            ->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid])
            ->whereIn('workspace_id', $names->keys())
            ->distinct()
            ->get(['workspace_id', 'currency'])
            ->map(function (Invoice $invoice) use ($workspaces, $today): array {
                $statement = $this->statements->for($workspaces->get($invoice->workspace_id), $today, $today, (string) $invoice->currency);

                return [
                    'workspace_id' => (int) $invoice->workspace_id,
                    'workspace' => (string) $workspaces->get($invoice->workspace_id)?->name,
                    'currency' => (string) $invoice->currency,
                    'balance' => $statement['closing'],
                    'ageing' => $statement['ageing'],
                ];
            })
            ->filter(fn (array $row): bool => $row['balance'] != 0.0 || array_sum(array_map(abs(...), $row['ageing'])) > 0)
            ->sortBy([['currency', 'asc'], ['balance', 'desc'], ['workspace', 'asc']])
            ->values();

        $totals = $rows->groupBy('currency')
            ->map(fn (Collection $rows): array => [
                'balance' => round((float) $rows->sum('balance'), 2),
                'ageing' => collect(array_keys(ClientStatement::Buckets))
                    ->mapWithKeys(fn (string $bucket): array => [$bucket => round((float) $rows->sum(fn (array $row): float => $row['ageing'][$bucket]), 2)])
                    ->all(),
            ])
            ->all();

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * Leads still waiting for an outcome, per client, by days since they
     * were received in the organization's calendar. A lead waits until it
     * is disbursed, given an outcome other than carry forward or on hold,
     * rejected in review, or found not distributable, a duplicate in the
     * LMS or rejected by it. Leads not yet delivered to the LMS are also
     * counted apart.
     *
     * @return Collection<int, array{workspace_id: ?int, workspace: ?string, ages: array<string, int>, waiting: int, not_with_lms: int}>
     */
    public function leadAgeing(): Collection
    {
        $today = CarbonImmutable::today(TenantContext::timezone());
        $since = fn (int $days): string => $today->subDays($days)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        $names = Workspace::query()->pluck('name', 'id');

        return Lead::query()
            ->where(fn (Builder $query) => $query->whereNull('lms_outcome')->orWhereIn('lms_outcome', [LmsOutcome::CarryForward->value, LmsOutcome::OnHold->value]))
            ->where(fn (Builder $query) => $query->whereNull('lms_milestone')->orWhere('lms_milestone', '!=', LmsMilestone::Disbursed->value))
            ->where(fn (Builder $query) => $query->whereNull('review_status')->orWhere('review_status', '!=', ReviewStatus::Rejected->value))
            ->whereNotIn('distribution_status', [DistributionStatus::NotDistributable->value, DistributionStatus::DuplicateInLms->value, DistributionStatus::RejectedByLms->value])
            ->selectRaw('workspace_id')
            ->selectRaw('SUM(CASE WHEN received_at >= ? THEN 1 ELSE 0 END) as days_0_7', [$since(7)])
            ->selectRaw('SUM(CASE WHEN received_at < ? AND received_at >= ? THEN 1 ELSE 0 END) as days_8_30', [$since(7), $since(30)])
            ->selectRaw('SUM(CASE WHEN received_at < ? AND received_at >= ? THEN 1 ELSE 0 END) as days_31_90', [$since(30), $since(90)])
            ->selectRaw('SUM(CASE WHEN received_at < ? THEN 1 ELSE 0 END) as over_90', [$since(90)])
            ->selectRaw('SUM(CASE WHEN distribution_status IN (?, ?, ?) THEN 1 ELSE 0 END) as not_with_lms', [DistributionStatus::Pending->value, DistributionStatus::HeldForReview->value, DistributionStatus::Failed->value])
            ->groupBy('workspace_id')
            ->toBase()
            ->get()
            ->map(function (object $row) use ($names): array {
                $ages = collect(array_keys(self::LeadAges))->mapWithKeys(fn (string $age): array => [$age => (int) $row->{$age}])->all();

                return [
                    'workspace_id' => $row->workspace_id === null ? null : (int) $row->workspace_id,
                    'workspace' => $row->workspace_id === null ? null : (string) $names->get((int) $row->workspace_id),
                    'ages' => $ages,
                    'waiting' => array_sum($ages),
                    'not_with_lms' => (int) $row->not_with_lms,
                ];
            })
            ->sortBy(fn (array $row): array => [$row['workspace'] === null ? 1 : 0, -$row['ages']['over_90'], -$row['waiting'], mb_strtolower((string) $row['workspace'])])
            ->values();
    }

    /**
     * How delivery stands for each active client: the month's committed
     * and delivered work, and what is late now: deliverables past their
     * due date, requests past their due time or waiting past the agreed
     * response time, and projects past their due date. A client with
     * nothing late is on track.
     *
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     * @return Collection<int, array{workspace_id: int, workspace: string, committed: int, delivered: int, overdue_deliverables: int, overdue_requests: int, unanswered_requests: int, overdue_projects: int, on_track: bool}>
     */
    public function deliveryHealth(CarbonImmutable $month): Collection
    {
        $names = $this->clients(activeOnly: true);
        $planned = $this->delivery->byClient($month)->keyBy('workspace_id');
        $count = fn (Builder $query): Collection => $query->selectRaw('workspace_id, COUNT(*) as total')->groupBy('workspace_id')->toBase()->pluck('total', 'workspace_id');

        $deliverables = $count(Deliverable::query()->overdue());
        $requests = $count(ClientRequest::query()->open()->where('due_at', '<', now()));
        $unanswered = $count(ClientRequest::query()->responseOverdue());
        $projects = $count(Project::query()->overdue());

        return $names
            ->map(function (string $name, int $id) use ($planned, $deliverables, $requests, $unanswered, $projects): array {
                $late = [
                    'overdue_deliverables' => (int) $deliverables->get($id, 0),
                    'overdue_requests' => (int) $requests->get($id, 0),
                    'unanswered_requests' => (int) $unanswered->get($id, 0),
                    'overdue_projects' => (int) $projects->get($id, 0),
                ];

                return [
                    'workspace_id' => $id,
                    'workspace' => $name,
                    'committed' => (int) ($planned->get($id)['committed'] ?? 0),
                    'delivered' => (int) ($planned->get($id)['delivered'] ?? 0),
                    ...$late,
                    'on_track' => array_sum($late) === 0,
                ];
            })
            ->sortBy(fn (array $row): array => [$row['on_track'] ? 1 : 0, mb_strtolower($row['workspace'])])
            ->values();
    }

    /**
     * The hours each client's active agreements in the month allot to team
     * members (the agreement's team, hours a month each, whole months)
     * against the time those and other members logged on the client in
     * the month, per client and member. Clients with neither are left out.
     *
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     * @return Collection<int, array{workspace_id: int, workspace: string, allocated_minutes: int, logged_minutes: int, members: list<array{user_id: int, name: string, allocated_minutes: int, logged_minutes: int}>}>
     */
    public function allocation(CarbonImmutable $month): Collection
    {
        $names = $this->clients();

        /** @var array<int, array<int, int>> $allocated */
        $allocated = [];

        ServiceAgreement::query()
            ->activeIn($month)
            ->whereIn('workspace_id', $names->keys())
            ->get(['id', 'workspace_id', 'team'])
            ->each(function (ServiceAgreement $agreement) use (&$allocated): void {
                foreach ((array) $agreement->team as $member) {
                    $hours = (int) ($member['hours_per_month'] ?? 0);

                    if ($hours > 0 && filled($member['user_id'] ?? null)) {
                        $allocated[(int) $agreement->workspace_id][(int) $member['user_id']] = ($allocated[(int) $agreement->workspace_id][(int) $member['user_id']] ?? 0) + $hours * 60;
                    }
                }
            });

        $logged = TimeEntry::query()
            ->whereIn('workspace_id', $names->keys())
            ->whereDate('worked_on', '>=', $month->startOfMonth()->toDateString())
            ->whereDate('worked_on', '<=', $month->endOfMonth()->toDateString())
            ->selectRaw('workspace_id, user_id, SUM(minutes) as minutes')
            ->groupBy('workspace_id', 'user_id')
            ->toBase()
            ->get()
            ->groupBy('workspace_id')
            ->map(fn (Collection $rows): array => $rows->mapWithKeys(fn (object $row): array => [(int) $row->user_id => (int) $row->minutes])->all());

        $clientIds = collect(array_keys($allocated))->merge($logged->keys())->map(fn (mixed $id): int => (int) $id)->unique();
        $people = User::query()
            ->whereKey(collect($allocated)->flatMap(fn (array $members): array => array_keys($members))->merge($logged->flatMap(fn (array $members): array => array_keys($members)))->unique()->all())
            ->pluck('name', 'id');

        return $clientIds
            ->map(function (int $id) use ($names, $allocated, $logged, $people): array {
                $planned = $allocated[$id] ?? [];
                $worked = $logged->get($id, []);
                $members = collect(array_keys($planned + $worked))
                    ->map(fn (int $userId): array => [
                        'user_id' => $userId,
                        'name' => (string) $people->get($userId, '—'),
                        'allocated_minutes' => $planned[$userId] ?? 0,
                        'logged_minutes' => $worked[$userId] ?? 0,
                    ])
                    ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                    ->values()
                    ->all();

                return [
                    'workspace_id' => $id,
                    'workspace' => (string) $names->get($id),
                    'allocated_minutes' => array_sum($planned),
                    'logged_minutes' => array_sum($worked),
                    'members' => $members,
                ];
            })
            ->sortBy('workspace', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * The clients the member can see, archived ones included unless only
     * active ones are asked for, as id => name.
     *
     * @return Collection<int, string>
     */
    private function clients(bool $activeOnly = false): Collection
    {
        $visible = TenantContext::workspaceIds();

        return Workspace::query()
            ->when($activeOnly, fn (Builder $query) => $query->where('status', 'active'))
            ->when($visible !== null, fn (Builder $query) => $query->whereKey($visible))
            ->orderBy('name')
            ->pluck('name', 'id');
    }

    /**
     * @return Collection<int, int>
     */
    private function inForceOn(CarbonImmutable $day): Collection
    {
        return ServiceAgreement::query()
            ->where('status', '!=', AgreementStatus::Draft)
            ->whereDate('starts_on', '<=', $day->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $day->toDateString()))
            ->distinct()
            ->pluck('workspace_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
    }
}
