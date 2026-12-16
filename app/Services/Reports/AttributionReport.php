<?php

namespace App\Services\Reports;

use App\Enums\AttributionDimension;
use App\Enums\AttributionModel;
use App\Enums\LmsMilestone;
use App\Models\LeadSource;
use App\Models\LeadSubmission;
use Illuminate\Support\Collection;

/**
 * Shares the credit for leads, and for what became of them in the LMS,
 * between their touchpoints. A touchpoint is a submission: the one that
 * created the lead and every repeat, from any source, oldest first. Each
 * lead gives exactly one unit of credit under every model, so each model's
 * column adds up to the number of leads.
 *
 * Leads are counted by the date FynnHub received them, like the other
 * reports. Outcomes are credited to every touchpoint of the lead, including
 * repeats received after the outcome was reached.
 *
 * The database numbers each lead's touchpoints and adds up the outcomes per
 * group, position and number of touchpoints; the models' weights are then
 * applied to those sums, so a year of leads is one grouped query.
 */
class AttributionReport
{
    /**
     * Metric => label.
     *
     * @var array<string, string>
     */
    public const array Metrics = [
        'leads' => 'Leads',
        'qualified' => 'Qualified',
        'approved' => 'Approved',
        'disbursed' => 'Disbursed',
        'disbursed_amount' => 'Disbursed amount',
    ];

    /**
     * Credit already computed by this instance, by filters and dimension.
     *
     * @var array<string, array<string, array<string, array<string, float>>>>
     */
    private array $computed = [];

    public function __construct(private LeadReport $leads) {}

    /**
     * Credit per touchpoint group, under every model at once.
     *
     * @return array<string, array<string, array<string, float>>> group => model => metric => credit
     */
    public function credit(ReportFilters $filters, AttributionDimension $dimension): array
    {
        return $this->computed[json_encode([$filters->toArray(), $dimension->value])] ??= $this->compute($filters, $dimension);
    }

    /**
     * @return array<string, array<string, array<string, float>>>
     */
    private function compute(ReportFilters $filters, AttributionDimension $dimension): array
    {
        $sources = LeadSource::query()->get(['id', 'name', 'channel'])->keyBy('id');
        $columns = $this->columns($dimension);
        $milestones = fn (LmsMilestone $from): string => "'".implode("', '", array_map(
            fn (LmsMilestone $milestone): string => $milestone->value,
            array_filter(LmsMilestone::cases(), fn (LmsMilestone $milestone): bool => $milestone->rank() >= $from->rank()),
        ))."'";

        $touchpoints = LeadSubmission::query()
            ->whereIn('lead_id', $this->leads->leads($filters)->select('id'))
            ->select(['id', 'lead_id', 'lead_source_id'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY lead_id ORDER BY received_at, id) AS touch_position')
            ->selectRaw('COUNT(*) OVER (PARTITION BY lead_id) AS touch_count')
            ->toBase();

        $groups = $touchpoints->newQuery()
            ->fromSub($touchpoints, 'touchpoints')
            ->join('leads', 'leads.id', '=', 'touchpoints.lead_id')
            ->leftJoin('lead_lms_states', 'lead_lms_states.lead_id', '=', 'touchpoints.lead_id')
            ->leftJoin('lead_attributions', 'lead_attributions.lead_submission_id', '=', 'touchpoints.id')
            ->select([...$columns, 'touchpoints.touch_position', 'touchpoints.touch_count'])
            ->selectRaw('COUNT(*) AS leads')
            ->selectRaw('SUM(CASE WHEN leads.lms_milestone IN ('.$milestones(LmsMilestone::Qualified).') THEN 1 ELSE 0 END) AS qualified')
            ->selectRaw('SUM(CASE WHEN leads.lms_milestone IN ('.$milestones(LmsMilestone::Approved).') THEN 1 ELSE 0 END) AS approved')
            ->selectRaw('SUM(CASE WHEN leads.lms_milestone = ? THEN 1 ELSE 0 END) AS disbursed', [LmsMilestone::Disbursed->value])
            ->selectRaw('SUM(COALESCE(lead_lms_states.disbursed_amount, 0)) AS disbursed_amount')
            ->groupBy([...$columns, 'touchpoints.touch_position', 'touchpoints.touch_count'])
            ->get();

        $credit = [];
        $weights = [];

        foreach ($groups as $row) {
            $group = $this->group($row, $dimension, $sources);
            $touches = (int) $row->touch_count;

            foreach (AttributionModel::cases() as $model) {
                $weight = ($weights[$model->value][$touches] ??= $model->weights($touches))[(int) $row->touch_position - 1];

                if ($weight === 0.0) {
                    continue;
                }

                foreach (array_keys(self::Metrics) as $metric) {
                    $credit[$group][$model->value][$metric] = ($credit[$group][$model->value][$metric] ?? 0.0) + $weight * (float) $row->{$metric};
                }
            }
        }

        return $credit;
    }

    /**
     * The touchpoint columns a dimension groups by.
     *
     * @return list<string>
     */
    private function columns(AttributionDimension $dimension): array
    {
        return match ($dimension) {
            AttributionDimension::Source, AttributionDimension::Channel => ['touchpoints.lead_source_id'],
            AttributionDimension::Campaign => ['lead_attributions.utm_campaign', 'lead_attributions.campaign_name'],
            AttributionDimension::SourceMedium => ['lead_attributions.utm_source', 'lead_attributions.utm_medium', 'lead_attributions.platform'],
            AttributionDimension::LandingPage => ['lead_attributions.page_path', 'lead_attributions.page_url'],
        };
    }

    /**
     * One model's credit per group, largest first.
     *
     * @return Collection<int, array<string, float|string>>
     */
    public function rows(ReportFilters $filters, AttributionModel $model, AttributionDimension $dimension): Collection
    {
        return collect($this->credit($filters, $dimension))
            ->map(fn (array $models, string $group): array => [
                'group' => $group,
                ...array_map(fn (float $value): float => round($value, 2), array_merge(array_fill_keys(array_keys(self::Metrics), 0.0), $models[$model->value] ?? [])),
            ])
            ->filter(fn (array $row): bool => $row['leads'] > 0)
            ->sortBy([['leads', 'desc'], ['group', 'asc']])
            ->values();
    }

    /**
     * Lead credit of every group under every model, to compare models.
     *
     * @return Collection<int, array<string, float|string>>
     */
    public function comparison(ReportFilters $filters, AttributionDimension $dimension): Collection
    {
        return collect($this->credit($filters, $dimension))
            ->map(fn (array $models, string $group): array => [
                'group' => $group,
                ...collect(AttributionModel::cases())->mapWithKeys(fn (AttributionModel $model): array => [$model->value => round($models[$model->value]['leads'] ?? 0.0, 2)])->all(),
            ])
            ->sortBy([[AttributionModel::LastTouch->value, 'desc'], ['group', 'asc']])
            ->values();
    }

    /**
     * The group of a touchpoint, from the columns of its dimension.
     *
     * @param  Collection<int, LeadSource>  $sources
     */
    private function group(object $touch, AttributionDimension $dimension, Collection $sources): string
    {
        return match ($dimension) {
            AttributionDimension::Source => ($sources[$touch->lead_source_id] ?? null)?->name ?? 'Unknown source',
            AttributionDimension::Channel => ($sources[$touch->lead_source_id] ?? null)?->channel?->getLabel() ?? 'Unknown channel',
            AttributionDimension::Campaign => $this->first($touch->utm_campaign, $touch->campaign_name) ?? '(no campaign)',
            AttributionDimension::SourceMedium => $this->sourceMedium($touch),
            AttributionDimension::LandingPage => $this->first($touch->page_path, $touch->page_url === null ? null : parse_url($touch->page_url, PHP_URL_PATH)) ?? '(no landing page)',
        };
    }

    private function sourceMedium(object $touch): string
    {
        if (filled($touch->utm_source) || filled($touch->utm_medium)) {
            return ($touch->utm_source ?: '(none)').' / '.($touch->utm_medium ?: '(none)');
        }

        return filled($touch->platform) ? $touch->platform.' / lead form' : '(direct or unknown)';
    }

    private function first(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
