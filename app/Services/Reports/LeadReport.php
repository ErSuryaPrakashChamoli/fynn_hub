<?php

namespace App\Services\Reports;

use App\Enums\DeliveryStatus;
use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\OutboundDelivery;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Lead volume, distribution and LMS progress figures for the dashboard and
 * the reports page. Every figure counts leads by the day FynnHub received
 * them (organization timezone), so stages are comparable within one range.
 */
class LeadReport
{
    /**
     * The counted stages, as column => label. Labels are used as CSV headers.
     *
     * @var array<string, string>
     */
    public const array Columns = [
        'received' => 'Leads received',
        'repeated' => 'With repeat submissions',
        'delivered' => 'Accepted by LMS',
        'pending' => 'Pending delivery',
        'rejected' => 'Rejected by LMS',
        'failed' => 'Delivery failed',
        'duplicate_in_lms' => 'Already in LMS',
        'not_distributable' => 'Not distributable',
        'held_for_review' => 'Held for review',
        'assigned' => 'Assigned or later',
        'processing' => 'Under processing',
        'approved' => 'Approved',
        'disbursed' => 'Disbursed',
    ];

    /**
     * Leads received in the range. MySQL is told to read the range through
     * the organization and date index: left to choose, it takes any index
     * that starts with the organization and reads all of its leads (four
     * times slower for 30 days of a year's leads). Other databases ignore
     * the hint.
     *
     * @return Builder<Lead>
     */
    public function leads(ReportFilters $filters): Builder
    {
        return Lead::query()
            ->useIndex('leads_organization_id_received_at_index')
            ->whereBetween('received_at', $filters->between())
            ->when($filters->sourceId, fn (Builder $query, int $id): Builder => $query->where('lead_source_id', $id))
            ->when($filters->productId, fn (Builder $query, int $id): Builder => $query->where('loan_product_id', $id))
            ->when($filters->workspaceId, fn (Builder $query, int $id): Builder => $query->where('workspace_id', $id));
    }

    /**
     * @return array<string, int>
     */
    public function totals(ReportFilters $filters): array
    {
        $row = $this->leads($filters)->selectRaw($this->aggregates())->toBase()->first();

        return $this->normalise((array) $row);
    }

    public function disbursedAmount(ReportFilters $filters): float
    {
        return (float) LeadLmsState::query()
            ->whereIn('lead_id', $this->leads($filters)->select('id'))
            ->sum('disbursed_amount');
    }

    /**
     * @return Collection<int, array<string, int|string>>
     */
    public function bySource(ReportFilters $filters): Collection
    {
        $names = LeadSource::query()->pluck('name', 'id');

        return $this->grouped($filters, 'lead_source_id')
            ->map(fn (array $row): array => ['name' => $names[$row['group']] ?? 'Unknown', ...$row])
            ->sortByDesc('received')
            ->values();
    }

    /**
     * @return Collection<int, array<string, int|string>>
     */
    public function byProduct(ReportFilters $filters): Collection
    {
        $names = LoanProduct::query()->pluck('name', 'id');

        return $this->grouped($filters, 'loan_product_id')
            ->map(fn (array $row): array => ['name' => $row['group'] === null ? 'Not specified' : ($names[$row['group']] ?? 'Unknown'), ...$row])
            ->sortByDesc('received')
            ->values();
    }

    /**
     * The stages per workspace (client or brand), keyed by workspace ID.
     *
     * @return Collection<int, array<string, int>>
     */
    public function byWorkspace(ReportFilters $filters): Collection
    {
        return $this->grouped($filters, 'workspace_id')
            ->mapWithKeys(fn (array $row): array => [(int) $row['group'] => array_diff_key($row, ['group' => true])]);
    }

    /**
     * Leads received per day of the organization's calendar, with every day
     * in the range present. Counted per local day in SQL, once for each
     * stretch of the range with one UTC offset: one stretch, unless the
     * range crosses a daylight-saving change.
     *
     * @return array<string, int>
     */
    public function daily(ReportFilters $filters): array
    {
        $counts = [];

        foreach ($this->offsetPeriods($filters) as [$start, $end, $offsetMinutes]) {
            $perDay = $this->leads($filters)
                ->when($start, fn (Builder $query, CarbonImmutable $start): Builder => $query->where('received_at', '>=', $start))
                ->when($end, fn (Builder $query, CarbonImmutable $end): Builder => $query->where('received_at', '<', $end))
                ->selectRaw($this->localDate($offsetMinutes).' as day, COUNT(*) as total')
                ->groupBy('day')
                ->toBase()
                ->pluck('total', 'day');

            foreach ($perDay as $day => $total) {
                $counts[(string) $day] = ($counts[(string) $day] ?? 0) + (int) $total;
            }
        }

        $days = [];

        for ($day = $filters->from; $day->lessThanOrEqualTo($filters->until); $day = $day->addDay()) {
            $days[$day->toDateString()] = (int) ($counts[$day->toDateString()] ?? 0);
        }

        return $days;
    }

    /**
     * Outbound deliveries queued in the range, by target. MySQL is told to
     * read the range through the organization and date index: left to
     * choose, it walks the organization's (status, date) index instead,
     * about fifteen times slower over a year.
     *
     * @return Collection<int, array<string, int|float|string>>
     */
    public function deliveryPerformance(ReportFilters $filters): Collection
    {
        $done = [DeliveryStatus::Delivered->value, DeliveryStatus::Duplicate->value];
        $waiting = [DeliveryStatus::Pending->value, DeliveryStatus::Sending->value, DeliveryStatus::Retrying->value];

        return OutboundDelivery::query()
            ->useIndex('outbound_deliveries_organization_id_created_at_index')
            ->whereBetween('created_at', $filters->between())
            ->when(TenantContext::workspaceIds() !== null, fn (Builder $query): Builder => $query->whereIn('lead_id', Lead::query()->select('id')))
            ->when($filters->workspaceId, fn (Builder $query, int $id): Builder => $query->whereIn('lead_id', Lead::query()->where('workspace_id', $id)->select('id')))
            ->selectRaw('target, COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as delivered', $done)
            ->selectRaw('SUM(CASE WHEN status IN (?, ?, ?) THEN 1 ELSE 0 END) as waiting', $waiting)
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as rejected', [DeliveryStatus::Rejected->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as failed', [DeliveryStatus::Failed->value])
            ->selectRaw('AVG(attempts) as average_attempts')
            ->groupBy('target')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'target' => (string) $row->target,
                'total' => (int) $row->total,
                'delivered' => (int) $row->delivered,
                'waiting' => (int) $row->waiting,
                'rejected' => (int) $row->rejected,
                'failed' => (int) $row->failed,
                'average_attempts' => round((float) $row->average_attempts, 2),
                'success_rate' => (int) $row->total === 0 ? 0.0 : round((int) $row->delivered / (int) $row->total * 100, 1),
            ]);
    }

    /**
     * The range split where the organization's UTC offset changes, each part
     * as [from, until, offset in minutes]. A null end is the range's own.
     *
     * @return list<array{0: ?CarbonImmutable, 1: ?CarbonImmutable, 2: int}>
     */
    private function offsetPeriods(ReportFilters $filters): array
    {
        [$from, $until] = $filters->between();
        $transitions = $filters->from->getTimezone()->getTransitions($from->getTimestamp(), $until->getTimestamp());

        if ($transitions === false || $transitions === []) {
            return [[null, null, intdiv($filters->from->getOffset(), 60)]];
        }

        $transitions = array_values($transitions);

        return array_map(fn (int $index): array => [
            $index === 0 ? null : CarbonImmutable::createFromTimestamp($transitions[$index]['ts'], 'UTC'),
            isset($transitions[$index + 1]) ? CarbonImmutable::createFromTimestamp($transitions[$index + 1]['ts'], 'UTC') : null,
            intdiv($transitions[$index]['offset'], 60),
        ], array_keys($transitions));
    }

    /**
     * SQL for the local date of received_at at a fixed UTC offset. The offset
     * is an integer from the timezone database, never input.
     */
    private function localDate(int $offsetMinutes): string
    {
        return match (Lead::query()->getConnection()->getDriverName()) {
            'sqlite' => "DATE(received_at, '".sprintf('%+d', $offsetMinutes)." minutes')",
            default => "DATE(DATE_ADD(received_at, INTERVAL {$offsetMinutes} MINUTE))",
        };
    }

    /**
     * @return Collection<int, array<string, int|string|null>>
     */
    private function grouped(ReportFilters $filters, string $column): Collection
    {
        return $this->leads($filters)
            ->selectRaw($column.' as group_key, '.$this->aggregates())
            ->groupBy($column)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['group' => $row->group_key, ...$this->normalise((array) $row)]);
    }

    /**
     * Portable SQL (MySQL and SQLite): enum values are inlined from PHP
     * enums, never from input.
     */
    private function aggregates(): string
    {
        $status = fn (DistributionStatus $status): string => "SUM(CASE WHEN distribution_status = '{$status->value}' THEN 1 ELSE 0 END)";
        $milestones = fn (LmsMilestone ...$milestones): string => "SUM(CASE WHEN lms_milestone IN ('".implode("','", array_map(fn (LmsMilestone $milestone): string => $milestone->value, $milestones))."') THEN 1 ELSE 0 END)";
        $assigned = array_filter(LmsMilestone::cases(), fn (LmsMilestone $milestone): bool => $milestone->rank() >= LmsMilestone::Assigned->rank());

        return implode(', ', [
            'COUNT(*) as received',
            'SUM(CASE WHEN submissions_count > 1 THEN 1 ELSE 0 END) as repeated',
            $status(DistributionStatus::Delivered).' as delivered',
            $status(DistributionStatus::Pending).' as pending',
            $status(DistributionStatus::RejectedByLms).' as rejected',
            $status(DistributionStatus::Failed).' as failed',
            $status(DistributionStatus::DuplicateInLms).' as duplicate_in_lms',
            $status(DistributionStatus::NotDistributable).' as not_distributable',
            $status(DistributionStatus::HeldForReview).' as held_for_review',
            $milestones(...$assigned).' as assigned',
            $milestones(LmsMilestone::Application, LmsMilestone::InProcess).' as processing',
            $milestones(LmsMilestone::Approved, LmsMilestone::Disbursed).' as approved',
            $milestones(LmsMilestone::Disbursed).' as disbursed',
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, int>
     */
    private function normalise(array $row): array
    {
        return collect(array_keys(self::Columns))
            ->mapWithKeys(fn (string $column): array => [$column => (int) ($row[$column] ?? 0)])
            ->all();
    }
}
