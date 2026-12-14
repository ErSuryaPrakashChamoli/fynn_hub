<?php

namespace App\Services\Reports;

use App\Enums\AttributionDimension;
use App\Enums\AttributionModel;
use App\Enums\LmsMilestone;
use App\Models\Lead;
use App\Models\LeadAttribution;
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
        $credit = [];

        $leads = $this->leads->leads($filters)
            ->select(['id', 'lead_source_id', 'lms_milestone'])
            ->with([
                'submissions' => fn ($query) => $query->select(['id', 'lead_id', 'lead_source_id', 'received_at'])->orderBy('received_at')->orderBy('id'),
                'submissions.attribution',
                'lmsState:id,lead_id,disbursed_amount',
            ])
            ->lazyById(500);

        foreach ($leads as $lead) {
            /** @var Lead $lead */
            $touches = $lead->submissions;

            if ($touches->isEmpty()) {
                continue;
            }

            $outcome = $this->outcome($lead);

            foreach (AttributionModel::cases() as $model) {
                foreach ($model->weights($touches->count()) as $index => $weight) {
                    if ($weight === 0.0) {
                        continue;
                    }

                    $group = $this->group($touches[$index], $dimension, $sources);

                    foreach ($outcome as $metric => $value) {
                        $credit[$group][$model->value][$metric] = ($credit[$group][$model->value][$metric] ?? 0.0) + $weight * $value;
                    }
                }
            }
        }

        return $credit;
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
            ->sortByDesc('leads')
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
            ->sortByDesc(AttributionModel::LastTouch->value)
            ->values();
    }

    /**
     * What the lead is worth to each metric (before sharing).
     *
     * @return array<string, float>
     */
    private function outcome(Lead $lead): array
    {
        $rank = $lead->lms_milestone?->rank() ?? 0;

        return [
            'leads' => 1.0,
            'qualified' => $rank >= LmsMilestone::Qualified->rank() ? 1.0 : 0.0,
            'approved' => $rank >= LmsMilestone::Approved->rank() ? 1.0 : 0.0,
            'disbursed' => $lead->lms_milestone === LmsMilestone::Disbursed ? 1.0 : 0.0,
            'disbursed_amount' => (float) ($lead->lmsState?->disbursed_amount ?? 0),
        ];
    }

    /**
     * @param  Collection<int, LeadSource>  $sources
     */
    private function group(LeadSubmission $touch, AttributionDimension $dimension, Collection $sources): string
    {
        $source = $sources[$touch->lead_source_id] ?? null;
        $attribution = $touch->attribution;

        return match ($dimension) {
            AttributionDimension::Source => $source?->name ?? 'Unknown source',
            AttributionDimension::Channel => $source?->channel?->getLabel() ?? 'Unknown channel',
            AttributionDimension::Campaign => $this->first($attribution?->utm_campaign, $attribution?->campaign_name) ?? '(no campaign)',
            AttributionDimension::SourceMedium => $this->sourceMedium($attribution),
            AttributionDimension::LandingPage => $this->first($attribution?->page_path, $attribution?->page_url === null ? null : parse_url($attribution->page_url, PHP_URL_PATH)) ?? '(no landing page)',
        };
    }

    private function sourceMedium(?LeadAttribution $attribution): string
    {
        if (filled($attribution?->utm_source) || filled($attribution?->utm_medium)) {
            return ($attribution->utm_source ?: '(none)').' / '.($attribution->utm_medium ?: '(none)');
        }

        return filled($attribution?->platform) ? $attribution->platform.' / lead form' : '(direct or unknown)';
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
