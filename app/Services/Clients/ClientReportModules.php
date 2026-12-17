<?php

namespace App\Services\Clients;

use App\Enums\CreatorCampaignStatus;
use App\Enums\Feature;
use App\Enums\InsightSource;
use App\Models\CreatorCampaign;
use App\Models\SeoProject;
use App\Models\Website;
use App\Models\Workspace;
use App\Services\Creators\CreatorCampaignReport;
use App\Services\Platform\Entitlements;
use App\Services\Reports\ReportFilters;
use App\Services\Reputation\ReputationReport;
use App\Services\Seo\SeoRankingReport;
use App\Services\Social\SocialInsights;
use App\Services\Website\WebsiteAnalytics;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * The figures of a client's month from the modules beyond leads, ads and
 * delivery, each taken from that module's own report so the client report
 * agrees with it: SEO rankings at the month's close, website traffic and
 * form submissions, engagement on the month's posts, reviews and mentions
 * published in the month, and creator campaigns running in the month (to
 * date, as the creator report shows them). Modules outside the plan are
 * left out.
 */
class ClientReportModules
{
    public function __construct(
        private Entitlements $entitlements,
        private SeoRankingReport $seo,
        private WebsiteAnalytics $website,
        private ReputationReport $reputation,
        private CreatorCampaignReport $creators,
        private SocialInsights $social,
    ) {}

    /**
     * The modules covered, as module => included in the plan.
     *
     * @return array{seo: bool, website: bool, social: bool, reputation: bool, creators: bool}
     */
    public function modules(): array
    {
        return [
            'seo' => $this->entitlements->allows(Feature::Seo),
            'website' => $this->entitlements->allows(Feature::WebsiteAnalytics),
            'social' => $this->entitlements->allows(Feature::SocialPublishing),
            'reputation' => $this->entitlements->allows(Feature::Reputation),
            'creators' => $this->entitlements->allows(Feature::CreatorCampaigns),
        ];
    }

    /**
     * The month's figures of the modules in the plan. Creator campaigns are
     * listed only when asked for, as their figures run to date rather than
     * by month.
     *
     * @param  CarbonImmutable  $month  any day of the month, in the organization's timezone
     * @return array<string, mixed>
     */
    public function figures(Workspace $workspace, CarbonImmutable $month, bool $withCampaigns = true): array
    {
        $modules = $this->modules();
        $filters = new ReportFilters($month->startOfMonth(), $month->endOfMonth());
        [$from, $until] = $filters->between();
        $figures = [];

        if ($modules['seo']) {
            $close = $month->endOfMonth()->startOfDay()->min(CarbonImmutable::today(TenantContext::timezone()));
            $keywords = SeoProject::query()
                ->where('workspace_id', $workspace->getKey())
                ->get()
                ->flatMap(fn (SeoProject $project) => $this->seo->keywords($project, $close));
            $bands = $this->seo->bands($keywords);
            $positions = $keywords->pluck('position')->filter(fn (?float $position): bool => $position !== null);

            $figures += [
                'seo_keywords' => $keywords->count(),
                'seo_top_3' => $bands['top_3'],
                'seo_top_10' => $bands['top_3'] + $bands['top_10'],
                'seo_average_position' => $positions->isEmpty() ? null : round((float) $positions->avg(), 1),
            ];
        }

        if ($modules['website']) {
            $totals = ['visitors' => 0, 'sessions' => 0, 'page_views' => 0, 'form_submissions' => 0];

            foreach (Website::query()->where('workspace_id', $workspace->getKey())->get() as $site) {
                foreach ($this->website->totals($site, $from, $until->addMicrosecond()) as $key => $value) {
                    $totals[$key] += $value;
                }
            }

            $figures += [
                'website_visitors' => $totals['visitors'],
                'website_sessions' => $totals['sessions'],
                'website_page_views' => $totals['page_views'],
                'website_form_submissions' => $totals['form_submissions'],
            ];
        }

        if ($modules['social']) {
            $social = $this->social->workspaceSummary((int) $workspace->getKey(), $from, $until);

            $figures += [
                'social_reach' => $social['reach'],
                'engagements' => $social['engagements'] ?? 0,
                'posts_measured' => $social['measured'],
                'followers' => $social['followers'],
                'social_as_of' => $social['as_of']?->toDateString(),
                'social_sources' => array_map(fn (InsightSource $source): string => $source->value, $social['sources']),
            ];
        }

        if ($modules['reputation']) {
            $summary = $this->reputation->summary($from, (int) $workspace->getKey(), $until);

            $figures += [
                'reviews' => $summary['reviews'],
                'average_rating' => $summary['average_rating'],
                'negative_items' => $summary['negative'],
                'response_rate' => $summary['response_rate'],
                'share_of_voice' => $summary['share_of_voice'],
            ];
        }

        if ($modules['creators'] && $withCampaigns) {
            $figures['creator_campaigns'] = CreatorCampaign::query()
                ->where('workspace_id', $workspace->getKey())
                ->whereIn('status', [CreatorCampaignStatus::Live, CreatorCampaignStatus::Completed])
                ->where(fn ($query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $month->endOfMonth()->toDateString()))
                ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $month->startOfMonth()->toDateString()))
                ->orderBy('name')
                ->get()
                ->map(function (CreatorCampaign $campaign): array {
                    $summary = $this->creators->summary($campaign);

                    return [
                        'name' => $campaign->name,
                        'currency' => $campaign->currency,
                        'published' => $summary['published'],
                        'reach' => $summary['reach'],
                        'engagements' => $summary['engagements'],
                        'leads' => $summary['leads'],
                        'qualified' => $summary['qualified'],
                        'cost' => $summary['cost'],
                        'cpql' => $summary['cpql'],
                    ];
                })
                ->all();
        }

        return $figures;
    }
}
