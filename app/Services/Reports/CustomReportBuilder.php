<?php

namespace App\Services\Reports;

use App\Enums\DistributionStatus;
use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReportDimension;
use App\Enums\ReportMetric;
use App\Enums\ReviewStatus;
use App\Models\CustomReport;
use App\Models\LeadLmsState;
use App\Models\LeadSource;
use App\Models\LmsEmployee;
use App\Models\LoanProduct;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;

/**
 * A custom report: the leads its filters and a range select, grouped by
 * one or two dimensions, with the metrics it shows. Only the dimensions of
 * ReportDimension and the metrics of ReportMetric exist, and only the
 * leads the member may see are counted. Counts and amounts are added up in
 * SQL; rates and averages are worked out from them, so totals and merged
 * groups (weeks, months) stay exact.
 */
class CustomReportBuilder
{
    /**
     * The most rows a report shows on screen; exports and totals cover
     * every group.
     */
    public const int MaxRows = 1000;

    /**
     * The sums behind every metric, as SQL column aliases.
     *
     * @var list<string>
     */
    private const array SumColumns = ['leads', 'accepted_by_lms', 'rejected_in_review', 'qualified', 'approved', 'disbursed', 'lost', 'approved_amount', 'disbursed_amount', 'score_total', 'scored'];

    /**
     * The key standing for "no value" (a lead without a product, an
     * employee or a team).
     */
    private const string NoValue = "\0";

    public function __construct(private LeadReport $leads) {}

    /**
     * The report's columns, its rows in reading order and a totals row.
     *
     * @return array{columns: list<string>, rows: list<list<string|int|float|null>>, totals: list<string|int|float|null>}
     */
    public function run(CustomReport $report, ReportFilters $filters): array
    {
        $dimensions = $report->dimensionList();
        $metrics = $report->metricList();
        $groups = [];

        foreach ($this->stretches($filters, $dimensions) as [$start, $end, $offset]) {
            $query = $this->leads->leads($filters)
                ->leftJoin('lead_lms_states', 'lead_lms_states.lead_id', '=', 'leads.id')
                ->leftJoin('lms_employees', fn (JoinClause $join): JoinClause => $join
                    ->on('lms_employees.lms_employee_id', '=', 'lead_lms_states.assignee_lms_id')
                    ->on('lms_employees.organization_id', '=', 'leads.organization_id')
                    ->on('lms_employees.lms_scope', '=', 'leads.lms_scope'))
                ->when($start, fn (Builder $query, CarbonImmutable $start): Builder => $query->where('leads.received_at', '>=', $start))
                ->when($end, fn (Builder $query, CarbonImmutable $end): Builder => $query->where('leads.received_at', '<', $end));
            $aliases = [];

            foreach ($dimensions as $index => $dimension) {
                $query->selectRaw($this->expression($dimension, $offset).' as d'.$index);
                $aliases[] = 'd'.$index;

                if ($dimension === ReportDimension::Employee) {
                    $query->selectRaw('leads.lms_scope as lms_scope');
                    $aliases[] = 'leads.lms_scope';
                }
            }

            foreach ($query->selectRaw($this->sums())->groupBy($aliases)->toBase()->get() as $row) {
                $keys = array_map(fn (ReportDimension $dimension, int $index): string => $this->key($dimension, $row->{'d'.$index}, (int) ($row->lms_scope ?? 0)), $dimensions, array_keys($dimensions));
                $id = implode("\n", $keys);
                $groups[$id] ??= ['keys' => $keys, 'sums' => array_fill_keys(self::SumColumns, 0)];

                foreach (self::SumColumns as $column) {
                    $groups[$id]['sums'][$column] += (float) $row->{$column};
                }
            }
        }

        $labels = $this->labels($dimensions, $groups);
        $groups = $this->sorted(array_values($groups), $dimensions, $labels, $metrics[0] ?? ReportMetric::Leads);
        $totals = array_fill_keys(self::SumColumns, 0);

        foreach ($groups as $group) {
            foreach (self::SumColumns as $column) {
                $totals[$column] += $group['sums'][$column];
            }
        }

        return [
            'columns' => [
                ...array_map(fn (ReportDimension $dimension): string => $dimension->getLabel(), $dimensions),
                ...array_map(fn (ReportMetric $metric): string => $metric->getLabel(), $metrics),
            ],
            'rows' => array_map(fn (array $group): array => [
                ...array_map(fn (int $index): string => $labels[$index][$group['keys'][$index]], array_keys($dimensions)),
                ...array_map(fn (ReportMetric $metric): int|float|null => self::value($metric, $group['sums']), $metrics),
            ], $groups),
            'totals' => [
                'Total',
                ...array_fill(0, count($dimensions) - 1, ''),
                ...array_map(fn (ReportMetric $metric): int|float|null => self::value($metric, $totals), $metrics),
            ],
        ];
    }

    /**
     * A metric from a group's sums: rates as a percentage of its leads,
     * the average quality score over its scored leads.
     *
     * @param  array<string, int|float>  $sums
     */
    public static function value(ReportMetric $metric, array $sums): int|float|null
    {
        $share = fn (string $column): ?float => $sums['leads'] > 0 ? round($sums[$column] / $sums['leads'] * 100, 1) : null;

        return match ($metric) {
            ReportMetric::ApprovedAmount, ReportMetric::DisbursedAmount => round((float) $sums[$metric->value], 2),
            ReportMetric::AverageQualityScore => $sums['scored'] > 0 ? round($sums['score_total'] / $sums['scored'], 1) : null,
            ReportMetric::QualifiedRate => $share('qualified'),
            ReportMetric::DisbursalRate => $share('disbursed'),
            default => (int) $sums[$metric->value],
        };
    }

    /**
     * Time dimensions are grouped by local day, once per stretch of the
     * range with one UTC offset; other dimensions in one query.
     *
     * @param  list<ReportDimension>  $dimensions
     * @return list<array{0: ?CarbonImmutable, 1: ?CarbonImmutable, 2: int}>
     */
    private function stretches(ReportFilters $filters, array $dimensions): array
    {
        foreach ($dimensions as $dimension) {
            if ($dimension->isTime()) {
                return $this->leads->offsetPeriods($filters);
            }
        }

        return [[null, null, 0]];
    }

    /**
     * SQL for a dimension, from enum values and offsets only, never input.
     */
    private function expression(ReportDimension $dimension, int $offset): string
    {
        return match ($dimension) {
            ReportDimension::Source => 'leads.lead_source_id',
            ReportDimension::Product => 'leads.loan_product_id',
            ReportDimension::Platform => 'leads.channel',
            ReportDimension::Client => 'leads.workspace_id',
            ReportDimension::Employee => 'lead_lms_states.assignee_lms_id',
            ReportDimension::Team => 'LOWER(lms_employees.team)',
            ReportDimension::Day, ReportDimension::Week, ReportDimension::Month => $this->leads->localDate($offset),
        };
    }

    /**
     * Portable SQL (MySQL and SQLite) for the sums: enum values are inlined
     * from PHP enums, never from input. Qualified and approved count every
     * later step; amounts approved count leads approved or later, amounts
     * disbursed only disbursed leads.
     */
    private function sums(): string
    {
        $from = fn (LmsMilestone $first): string => "'".implode("','", array_map(
            fn (LmsMilestone $milestone): string => $milestone->value,
            array_filter(LmsMilestone::cases(), fn (LmsMilestone $milestone): bool => $milestone->rank() >= $first->rank()),
        ))."'";
        $disbursed = "leads.lms_milestone = '".LmsMilestone::Disbursed->value."'";
        $approved = 'leads.lms_milestone IN ('.$from(LmsMilestone::Approved).')';

        return implode(', ', [
            'COUNT(*) as leads',
            "SUM(CASE WHEN leads.distribution_status = '".DistributionStatus::Delivered->value."' THEN 1 ELSE 0 END) as accepted_by_lms",
            "SUM(CASE WHEN leads.review_status = '".ReviewStatus::Rejected->value."' THEN 1 ELSE 0 END) as rejected_in_review",
            'SUM(CASE WHEN leads.lms_milestone IN ('.$from(LmsMilestone::Qualified).') THEN 1 ELSE 0 END) as qualified',
            "SUM(CASE WHEN {$approved} THEN 1 ELSE 0 END) as approved",
            "SUM(CASE WHEN {$disbursed} THEN 1 ELSE 0 END) as disbursed",
            "SUM(CASE WHEN leads.lms_outcome IN ('".LmsOutcome::NotInterested->value."', '".LmsOutcome::NotEligible->value."') THEN 1 ELSE 0 END) as lost",
            "SUM(CASE WHEN {$approved} THEN COALESCE(lead_lms_states.approved_amount, 0) ELSE 0 END) as approved_amount",
            "SUM(CASE WHEN {$disbursed} THEN COALESCE(lead_lms_states.disbursed_amount, 0) ELSE 0 END) as disbursed_amount",
            'SUM(COALESCE(leads.quality_score, 0)) as score_total',
            'COUNT(leads.quality_score) as scored',
        ]);
    }

    /**
     * A group's key for a dimension: the local day folded into its week
     * (from Monday) or month, an employee with the LMS whose they are.
     */
    private function key(ReportDimension $dimension, mixed $value, int $lmsScope): string
    {
        if ($value === null || $value === '') {
            return self::NoValue;
        }

        return match ($dimension) {
            ReportDimension::Week => CarbonImmutable::parse((string) $value)->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
            ReportDimension::Month => substr((string) $value, 0, 7),
            ReportDimension::Employee => LmsEmployee::key($lmsScope, (string) $value),
            default => (string) $value,
        };
    }

    /**
     * Each dimension's labels by key.
     *
     * @param  list<ReportDimension>  $dimensions
     * @param  array<string, array{keys: list<string>, sums: array<string, int|float>}>  $groups
     * @return list<array<string, string>>
     */
    private function labels(array $dimensions, array $groups): array
    {
        return array_map(function (ReportDimension $dimension, int $index) use ($groups): array {
            $keys = array_values(array_diff(array_unique(array_map(fn (array $group): string => $group['keys'][$index], $groups)), [self::NoValue]));
            $names = match ($dimension) {
                ReportDimension::Source => LeadSource::query()->whereKey($keys)->pluck('name', 'id')->all(),
                ReportDimension::Product => LoanProduct::query()->whereKey($keys)->pluck('name', 'id')->all(),
                ReportDimension::Client => Workspace::query()->whereKey($keys)->pluck('name', 'id')->all(),
                ReportDimension::Platform => array_combine($keys, array_map(fn (string $key): string => LeadChannel::tryFrom($key)?->getLabel() ?? $key, $keys)),
                ReportDimension::Employee => $this->employeeNames($keys),
                ReportDimension::Team => LmsEmployee::query()->whereNotNull('team')->orderBy('team')->pluck('team')->unique(fn (string $team): string => mb_strtolower($team))->mapWithKeys(fn (string $team): array => [mb_strtolower($team) => $team])->all(),
                ReportDimension::Day => array_combine($keys, array_map(fn (string $key): string => CarbonImmutable::parse($key)->format('d M Y'), $keys)),
                ReportDimension::Week => array_combine($keys, array_map(fn (string $key): string => 'Week of '.CarbonImmutable::parse($key)->format('d M Y'), $keys)),
                ReportDimension::Month => array_combine($keys, array_map(fn (string $key): string => CarbonImmutable::parse($key.'-01')->format('M Y'), $keys)),
            };
            $labels = [self::NoValue => match ($dimension) {
                ReportDimension::Product => 'Not specified',
                ReportDimension::Employee => 'Not with an employee',
                ReportDimension::Team => 'No team',
                default => 'Unknown',
            }];

            foreach ($keys as $key) {
                $labels[$key] = (string) ($names[$key] ?? $key);
            }

            return $labels;
        }, $dimensions, array_keys($dimensions));
    }

    /**
     * Employees' names by key: as the directory has them, otherwise as the
     * LMS gave them with a lead, otherwise their id there.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function employeeNames(array $keys): array
    {
        $ids = array_combine($keys, array_map(fn (string $key): string => Str::after($key, ':'), $keys));
        $onLeads = LeadLmsState::query()
            ->join('leads', 'leads.id', '=', 'lead_lms_states.lead_id')
            ->whereIn('lead_lms_states.assignee_lms_id', array_values(array_unique($ids)))
            ->whereNotNull('lead_lms_states.assignee_name')
            ->distinct()
            ->toBase()
            ->get(['leads.lms_scope', 'lead_lms_states.assignee_lms_id', 'lead_lms_states.assignee_name'])
            ->mapWithKeys(fn (object $row): array => [LmsEmployee::key((int) $row->lms_scope, (string) $row->assignee_lms_id) => (string) $row->assignee_name])
            ->all();

        return array_replace($ids, $onLeads, LmsEmployee::namesByKey($keys));
    }

    /**
     * Groups in reading order: by the first dimension, then within it by
     * the second. Times run in order; anything else by its total of the
     * report's first metric, largest first, then by name, with "no value"
     * last.
     *
     * @param  list<array{keys: list<string>, sums: array<string, int|float>}>  $groups
     * @param  list<ReportDimension>  $dimensions
     * @param  list<array<string, string>>  $labels
     * @return list<array{keys: list<string>, sums: array<string, int|float>}>
     */
    private function sorted(array $groups, array $dimensions, array $labels, ReportMetric $metric): array
    {
        $firstTotals = [];

        foreach ($groups as $group) {
            $firstTotals[$group['keys'][0]] ??= array_fill_keys(self::SumColumns, 0);

            foreach (self::SumColumns as $column) {
                $firstTotals[$group['keys'][0]][$column] += $group['sums'][$column];
            }
        }

        $compare = function (int $index, array $first, array $second, array $firstSums, array $secondSums) use ($dimensions, $labels, $metric): int {
            [$firstKey, $secondKey] = [$first['keys'][$index], $second['keys'][$index]];

            if ($firstKey === $secondKey) {
                return 0;
            }

            if ($firstKey === self::NoValue || $secondKey === self::NoValue) {
                return $firstKey === self::NoValue ? 1 : -1;
            }

            if ($dimensions[$index]->isTime()) {
                return strcmp($firstKey, $secondKey);
            }

            return (self::value($metric, $secondSums) ?? -1) <=> (self::value($metric, $firstSums) ?? -1)
                ?: strnatcasecmp($labels[$index][$firstKey], $labels[$index][$secondKey])
                ?: strcmp($firstKey, $secondKey);
        };

        usort($groups, fn (array $first, array $second): int => $compare(0, $first, $second, $firstTotals[$first['keys'][0]], $firstTotals[$second['keys'][0]])
            ?: (isset($dimensions[1]) ? $compare(1, $first, $second, $first['sums'], $second['sums']) : 0));

        return $groups;
    }
}
