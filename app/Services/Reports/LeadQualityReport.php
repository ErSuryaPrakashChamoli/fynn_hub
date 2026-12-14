<?php

namespace App\Services\Reports;

use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReviewStatus;
use App\Models\LeadSource;
use Illuminate\Support\Collection;

/**
 * Lead quality by source, judged by what the LMS reports (qualified,
 * approved, disbursed, or dropped as not interested or not eligible) and by
 * reviewers' rejections; and the intake quality score checked against those
 * outcomes, by score band.
 */
class LeadQualityReport
{
    /**
     * Rate column => label; rates are a share of the group's leads.
     *
     * @var array<string, string>
     */
    public const array Rates = [
        'rejected' => 'Rejected in review',
        'qualified' => 'Qualified or later',
        'approved' => 'Approved',
        'disbursed' => 'Disbursed',
        'lost' => 'Not interested / not eligible',
    ];

    public function __construct(private LeadReport $leads) {}

    /**
     * @return Collection<int, array<string, int|float|string|null>>
     */
    public function bySource(ReportFilters $filters): Collection
    {
        $names = LeadSource::query()->pluck('name', 'id');

        return $this->leads->leads($filters)
            ->selectRaw('lead_source_id as group_key, '.$this->aggregates())
            ->groupBy('lead_source_id')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['group' => $names[$row->group_key] ?? 'Unknown', ...$this->normalise($row)])
            ->sortByDesc('leads')
            ->values();
    }

    /**
     * Outcomes per score band: a good score predicts better outcomes.
     *
     * @return Collection<int, array<string, int|float|string|null>>
     */
    public function byScoreBand(ReportFilters $filters): Collection
    {
        $band = "CASE WHEN quality_score IS NULL THEN 'Not scored' WHEN quality_score >= 70 THEN 'High (70–100)' WHEN quality_score >= 40 THEN 'Medium (40–69)' ELSE 'Low (0–39)' END";
        $order = ['High (70–100)', 'Medium (40–69)', 'Low (0–39)', 'Not scored'];

        return $this->leads->leads($filters)
            ->selectRaw("{$band} as group_key, ".$this->aggregates())
            ->groupByRaw($band)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['group' => (string) $row->group_key, ...$this->normalise($row)])
            ->sortBy(fn (array $row): int|false => array_search($row['group'], $order, true))
            ->values();
    }

    /**
     * Portable SQL; enum values are inlined from PHP enums, never input.
     */
    private function aggregates(): string
    {
        $in = fn (string $column, array $values): string => "SUM(CASE WHEN {$column} IN ('".implode("','", $values)."') THEN 1 ELSE 0 END)";
        $from = fn (LmsMilestone $first): array => array_map(
            fn (LmsMilestone $milestone): string => $milestone->value,
            array_filter(LmsMilestone::cases(), fn (LmsMilestone $milestone): bool => $milestone->rank() >= $first->rank()),
        );

        return implode(', ', [
            'COUNT(*) as leads',
            'AVG(quality_score) as average_score',
            $in('review_status', [ReviewStatus::Rejected->value]).' as rejected',
            $in('lms_milestone', $from(LmsMilestone::Qualified)).' as qualified',
            $in('lms_milestone', $from(LmsMilestone::Approved)).' as approved',
            $in('lms_milestone', [LmsMilestone::Disbursed->value]).' as disbursed',
            $in('lms_outcome', [LmsOutcome::NotInterested->value, LmsOutcome::NotEligible->value]).' as lost',
        ]);
    }

    /**
     * @return array<string, int|float|null>
     */
    private function normalise(object $row): array
    {
        $leads = (int) $row->leads;
        $rates = [];

        foreach (array_keys(self::Rates) as $column) {
            $rates[$column] = (int) $row->{$column};
            $rates[$column.'_rate'] = $leads === 0 ? 0.0 : round((int) $row->{$column} / $leads * 100, 1);
        }

        return [
            'leads' => $leads,
            'average_score' => $row->average_score === null ? null : round((float) $row->average_score, 1),
            ...$rates,
        ];
    }
}
