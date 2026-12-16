<?php

namespace App\Services\Creators;

use App\Enums\CreatorDeliverableStatus;
use App\Enums\LmsMilestone;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use App\Models\Invoice;
use App\Models\Lead;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * What each creator in a campaign cost and brought. Cost is the agreed fee
 * of signed and completed creators. Leads count for the campaign when the
 * submission that created them carried its tracking code as UTM campaign,
 * and for a creator when it also carried theirs as UTM content (both
 * matched whatever their case); leads with the campaign's code and no
 * known creator code are shown apart. Qualified means the lead reached
 * "qualified" in the LMS. Reach, views, engagements and clicks add up each
 * published piece's verified figures where a member checked them, and the
 * creator's reported figures otherwise; how many pieces were verified is
 * shown beside them.
 */
class CreatorCampaignReport
{
    /**
     * Lead counts already read, by campaign ID.
     *
     * @var array<int, array<string, array{0: int, 1: int}>>
     */
    private array $leads = [];

    /**
     * @return Collection<int, array{collaboration: CreatorCollaboration, creator: string, cost: ?float, paid: float, content: int, published: int, verified: int, views: int, reach: int, engagements: int, clicks: int, leads: int, qualified: int, cpl: ?float, cpql: ?float, cost_per_thousand_views: ?float, engagement_rate: ?float}>
     */
    public function creators(CreatorCampaign $campaign): Collection
    {
        $collaborations = $campaign->collaborations()->with(['creator', 'deliverables'])->orderBy('id')->get();
        $leads = $this->leads($campaign);

        return $collaborations->map(function (CreatorCollaboration $collaboration) use ($leads): array {
            $published = $collaboration->deliverables->where('status', CreatorDeliverableStatus::Published);
            [$count, $qualified] = $leads[$collaboration->tracking_code] ?? [0, 0];

            return $this->ratios([
                'collaboration' => $collaboration,
                'creator' => $collaboration->creator->name,
                'cost' => $collaboration->status->isCommitted() && $collaboration->fee !== null ? Invoice::toMinor($collaboration->fee) / 100 : null,
                'paid' => Invoice::toMinor($collaboration->amount_paid) / 100,
                'content' => $collaboration->deliverables->count(),
                'published' => $published->count(),
                'verified' => $published->filter(fn (CreatorDeliverable $deliverable): bool => $deliverable->isVerified())->count(),
                ...$this->figures($published),
                'leads' => $count,
                'qualified' => $qualified,
            ]);
        });
    }

    /**
     * The campaign as a whole, with leads that carried its code but no
     * creator's.
     *
     * @param  Collection<int, array<string, mixed>>|null  $creators
     * @return array{cost: float, budget: ?float, paid: float, content: int, published: int, verified: int, views: int, reach: int, engagements: int, clicks: int, leads: int, qualified: int, untagged_leads: int, cpl: ?float, cpql: ?float, cost_per_thousand_views: ?float, engagement_rate: ?float}
     */
    public function summary(CreatorCampaign $campaign, ?Collection $creators = null): array
    {
        $creators ??= $this->creators($campaign);
        $leads = $this->leads($campaign);
        $codes = $creators->map(fn (array $row): string => $row['collaboration']->tracking_code)->all();
        $untagged = collect($leads)->except($codes);
        $sum = fn (string $key): int => (int) $creators->sum($key);

        return $this->ratios([
            'cost' => round((float) $creators->sum(fn (array $row): float => $row['cost'] ?? 0.0), 2),
            'budget' => $campaign->budget === null ? null : Invoice::toMinor($campaign->budget) / 100,
            'paid' => round((float) $creators->sum('paid'), 2),
            'content' => $sum('content'),
            'published' => $sum('published'),
            'verified' => $sum('verified'),
            'views' => $sum('views'),
            'reach' => $sum('reach'),
            'engagements' => $sum('engagements'),
            'clicks' => $sum('clicks'),
            'leads' => $sum('leads') + (int) $untagged->sum(fn (array $pair): int => $pair[0]),
            'qualified' => $sum('qualified') + (int) $untagged->sum(fn (array $pair): int => $pair[1]),
            'untagged_leads' => (int) $untagged->sum(fn (array $pair): int => $pair[0]),
        ]);
    }

    /**
     * Leads and qualified leads by the creator code (UTM content, lower
     * case, '' for none) of the submission that created them.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public function leads(CreatorCampaign $campaign): array
    {
        $qualified = array_map(
            fn (LmsMilestone $milestone): string => $milestone->value,
            array_values(array_filter(LmsMilestone::cases(), fn (LmsMilestone $milestone): bool => $milestone->rank() >= LmsMilestone::Qualified->rank())),
        );

        return $this->leads[$campaign->getKey()] ??= Lead::query()
            ->where('leads.workspace_id', $campaign->workspace_id)
            ->join('lead_attributions', 'lead_attributions.lead_id', '=', 'leads.id')
            ->where('lead_attributions.utm_campaign', 'like', $campaign->tracking_code)
            ->whereNotExists(fn (QueryBuilder $query): QueryBuilder => $query->from('lead_submissions as earlier')
                ->whereColumn('earlier.lead_id', 'leads.id')
                ->whereColumn('earlier.id', '<', 'lead_attributions.lead_submission_id'))
            ->selectRaw("LOWER(COALESCE(lead_attributions.utm_content, '')) as code, COUNT(*) as leads, SUM(CASE WHEN leads.lms_milestone IN (".implode(', ', array_fill(0, count($qualified), '?')).') THEN 1 ELSE 0 END) as qualified', $qualified)
            ->groupBy('code')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [trim((string) $row->code) => [(int) $row->leads, (int) $row->qualified]])
            ->all();
    }

    /**
     * @param  Collection<int, CreatorDeliverable>  $published
     * @return array{views: int, reach: int, engagements: int, clicks: int}
     */
    private function figures(Collection $published): array
    {
        $totals = array_fill_keys(CreatorDeliverable::Metrics, 0);

        foreach ($published as $deliverable) {
            $prefix = $deliverable->isVerified() ? 'verified_' : 'reported_';

            foreach (CreatorDeliverable::Metrics as $metric) {
                $totals[$metric] += (int) $deliverable->{$prefix.$metric};
            }
        }

        return $totals;
    }

    /**
     * Cost per lead and qualified lead, per thousand views, and engagements
     * over reach in percent; null where there is nothing to divide by.
     *
     * @template TRow of array<string, mixed>
     *
     * @param  TRow  $row
     * @return TRow
     */
    private function ratios(array $row): array
    {
        $cost = $row['cost'];

        return [
            ...$row,
            'cpl' => $cost !== null && $row['leads'] > 0 ? round($cost / $row['leads'], 2) : null,
            'cpql' => $cost !== null && $row['qualified'] > 0 ? round($cost / $row['qualified'], 2) : null,
            'cost_per_thousand_views' => $cost !== null && $row['views'] > 0 ? round($cost / $row['views'] * 1000, 2) : null,
            'engagement_rate' => $row['reach'] > 0 ? round($row['engagements'] / $row['reach'] * 100, 2) : null,
        ];
    }
}
