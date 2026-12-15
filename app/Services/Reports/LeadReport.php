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
     * @return Builder<Lead>
     */
    public function leads(ReportFilters $filters): Builder
    {
        return Lead::query()
            ->whereBetween('received_at', $filters->between())
            ->when($filters->sourceId, fn (Builder $query, int $id): Builder => $query->where('lead_source_id', $id))
            ->when($filters->productId, fn (Builder $query, int $id): Builder => $query->where('loan_product_id', $id));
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
     * in the range present. Counted per UTC minute in SQL (portable, and
     * every timezone offset is whole minutes), then moved to local days.
     *
     * @return array<string, int>
     */
    public function daily(ReportFilters $filters): array
    {
        $perMinute = $this->leads($filters)
            ->selectRaw('SUBSTR(received_at, 1, 16) as minute, COUNT(*) as total')
            ->groupBy('minute')
            ->toBase()
            ->pluck('total', 'minute');

        $counts = [];

        foreach ($perMinute as $minute => $total) {
            $day = CarbonImmutable::createFromFormat('Y-m-d H:i', (string) $minute, 'UTC')->setTimezone($filters->from->getTimezone())->toDateString();
            $counts[$day] = ($counts[$day] ?? 0) + (int) $total;
        }

        $days = [];

        for ($day = $filters->from; $day->lessThanOrEqualTo($filters->until); $day = $day->addDay()) {
            $days[$day->toDateString()] = (int) ($counts[$day->toDateString()] ?? 0);
        }

        return $days;
    }

    /**
     * Outbound deliveries queued in the range, by target.
     *
     * @return Collection<int, array<string, int|float|string>>
     */
    public function deliveryPerformance(ReportFilters $filters): Collection
    {
        $done = [DeliveryStatus::Delivered->value, DeliveryStatus::Duplicate->value];
        $waiting = [DeliveryStatus::Pending->value, DeliveryStatus::Sending->value, DeliveryStatus::Retrying->value];

        return OutboundDelivery::query()
            ->whereBetween('created_at', $filters->between())
            ->when(TenantContext::workspaceIds() !== null, fn (Builder $query): Builder => $query->whereIn('lead_id', Lead::query()->select('id')))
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
