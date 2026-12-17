<?php

use App\Enums\AiOutcome;
use App\Enums\ClientReportStatus;
use App\Enums\DistributionStatus;
use App\Enums\InsightSource;
use App\Enums\LmsMilestone;
use App\Enums\Plan;
use App\Enums\PublicationStatus;
use App\Enums\Sentiment;
use App\Models\AiUsage;
use App\Models\AuditLog;
use App\Models\ClientReport;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use App\Models\Lead;
use App\Models\Publication;
use App\Models\PublicationInsight;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\SocialAccountInsight;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Models\Workspace;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiReply;
use App\Services\Clients\ClientReports;
use App\Services\Creators\CreatorCampaignReport;
use App\Services\Reputation\ReputationReport;
use App\Services\Website\WebsiteAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Asia/Kolkata'));
    $this->manager = User::factory()->admin()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Homes']);
});

/**
 * A lead of the given workspace received at a local time.
 */
function leadReceived(Workspace $workspace, string $at, array $attributes = []): Lead
{
    return Lead::factory()->create(['workspace_id' => $workspace->id, 'received_at' => CarbonImmutable::parse($at, 'Asia/Kolkata')->utc(), ...$attributes]);
}

it('prepares a draft with the client\'s figures for the month and the month before, frozen', function () {
    leadReceived($this->workspace, '2026-11-03 10:00', ['distribution_status' => DistributionStatus::Delivered, 'lms_milestone' => LmsMilestone::Approved]);
    leadReceived($this->workspace, '2026-11-30 23:30');
    leadReceived($this->workspace, '2026-10-12 09:00');
    leadReceived(Workspace::factory()->create(), '2026-11-10 09:00');

    $report = app(ClientReports::class)->prepare($this->workspace, CarbonImmutable::parse('2026-11-20', 'Asia/Kolkata'), $this->manager);
    leadReceived($this->workspace, '2026-11-15 09:00');

    expect($report->fresh())
        ->status->toBe(ClientReportStatus::Draft)
        ->month->toDateString()->toBe('2026-11-01')
        ->prepared_by_user_id->toBe($this->manager->id)
        ->summary->toBeNull()
        ->and($report->fresh()->figures['current'])->toMatchArray(['received' => 2, 'delivered' => 1, 'approved' => 1, 'disbursed' => 0])->not->toHaveKeys(['workspace', 'workspace_id'])
        ->and($report->fresh()->figures['previous'])->toMatchArray(['received' => 1, 'delivered' => 0])
        ->and($report->fresh()->figures['modules'])->toBe(['ads' => true, 'delivery' => true, 'social' => true, 'marketing' => true, 'seo' => true, 'website' => true, 'reputation' => true, 'creators' => true])
        ->and(AuditLog::query()->where('action', 'client_report.prepared')->sole()->subject_id)->toBe($report->id);
});

it('takes the figures again for a draft', function () {
    $report = app(ClientReports::class)->prepare($this->workspace, CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'), $this->manager);
    leadReceived($this->workspace, '2026-12-14 10:00');
    $this->travel(1)->hour();

    app(ClientReports::class)->refreshFigures($report, $this->manager);

    expect($report->fresh())
        ->figures->current->received->toBe(1)
        ->figures_at->toEqual(now()->startOfSecond());
});

it('refuses a month that has not started and a second report for the same month', function () {
    $reports = app(ClientReports::class);
    $reports->prepare($this->workspace, CarbonImmutable::parse('2026-11-01', 'Asia/Kolkata'), $this->manager);

    expect(fn () => $reports->prepare($this->workspace, CarbonImmutable::parse('2027-01-01', 'Asia/Kolkata'), $this->manager))
        ->toThrow(ValidationException::class, 'this month or an earlier one')
        ->and(fn () => $reports->prepare($this->workspace, CarbonImmutable::parse('2026-11-28', 'Asia/Kolkata'), $this->manager))
        ->toThrow(ValidationException::class, 'Acme Homes already has a report for November 2026.')
        ->and(ClientReport::query()->count())->toBe(1);
});

it('refuses a client that is not active', function () {
    $this->workspace->update(['status' => 'archived']);

    app(ClientReports::class)->prepare($this->workspace, CarbonImmutable::parse('2026-11-01', 'Asia/Kolkata'), $this->manager);
})->throws(ValidationException::class, 'Acme Homes is not an active client you can report on.');

it('suggests a summary from the report\'s own figures only, and saves nothing', function () {
    $ai = aiAnswers(new AiReply("  Leads rose to 120 from 95.\n\nSuggestions: review the budget.  ", 'claude-opus-5-5', 700, 120));
    switchOnAiDrafting();
    $report = ClientReport::factory()->create(['workspace_id' => $this->workspace->id]);

    $summary = app(ClientReports::class)->suggestSummary($report, $this->manager, '  Mention the festive campaign  ');

    expect($summary)->toBe("Leads rose to 120 from 95.\n\nSuggestions: review the budget.")
        ->and($report->fresh()->summary)->toBeNull()
        ->and($ai->prompts[0]->instructions)
        ->toContain("monthly report that {$this->organization->name} gives Acme Homes")
        ->toContain('Use only the figures given.')
        ->and($ai->prompts[0]->input)->toBe(implode("\n", [
            'Month: November 2026',
            'Client: Acme Homes',
            '',
            '<figures>',
            '- Leads received: 120 (October 2026: 95)',
            '- Leads accepted by the LMS: 110 (October 2026: 90)',
            '- Leads approved: 30 (October 2026: 22)',
            '- Leads disbursed: 12 (October 2026: 9)',
            '- Ad spend (INR): 45,000.00 (October 2026: 40,000.00)',
            '- Cost per lead from ads (INR): 375.00 (October 2026: 421.05)',
            '- Requests open when prepared: 2 (October 2026: 2)',
            '</figures>',
            '',
            'The team\'s guidance for this summary: Mention the festive campaign',
        ]))
        ->and(AiUsage::query()->sole())->purpose->toBe('client_report.summary')->subject_id->toBe($report->id)->user_id->toBe($this->manager->id);
});

it('suggests a summary only for a draft, and only when AI drafting is available', function (Closure $arrange, string $message) {
    aiAnswers(new AiDraftFailed('The AI declined to draft this. Write it yourself.', AiOutcome::Refused, 'claude-opus-5-5', 500, 5));
    $report = $arrange();

    expect(fn () => app(ClientReports::class)->suggestSummary($report, $this->manager))->toThrow(ValidationException::class, $message);
})->with([
    'published' => [function () {
        switchOnAiDrafting();

        return ClientReport::factory()->published()->create();
    }, 'withdraw it first'],
    'AI switched off' => [fn () => ClientReport::factory()->create(), 'AI drafting is switched off in organization settings.'],
    'declined by the AI' => [function () {
        switchOnAiDrafting();

        return ClientReport::factory()->create();
    }, 'The AI declined to draft this.'],
]);

it('publishes a report with a summary, and withdraws it for a correction', function () {
    $reports = app(ClientReports::class);
    $report = ClientReport::factory()->create(['workspace_id' => $this->workspace->id]);

    expect(fn () => $reports->publish($report, $this->manager))->toThrow(ValidationException::class, 'Write the summary before publishing.');

    $reports->saveSummary($report, "  Leads rose to 120.\n  ", $this->manager);
    $reports->publish($report, $this->manager);

    expect($report->fresh())
        ->summary->toBe('Leads rose to 120.')
        ->status->toBe(ClientReportStatus::Published)
        ->published_by_user_id->toBe($this->manager->id)
        ->published_at->toEqual(now()->startOfSecond())
        ->and(fn () => $reports->saveSummary($report, 'Changed', $this->manager))->toThrow(ValidationException::class, 'withdraw it first')
        ->and(fn () => $reports->refreshFigures($report, $this->manager))->toThrow(ValidationException::class, 'withdraw it first');

    $reports->withdraw($report, $this->manager);

    expect($report->fresh())->status->toBe(ClientReportStatus::Draft)->published_at->toBeNull()->published_by_user_id->toBeNull()
        ->and(fn () => $reports->withdraw($report, $this->manager))->toThrow(ValidationException::class, 'Only a published report can be withdrawn.')
        ->and(AuditLog::query()->whereIn('action', ['client_report.written', 'client_report.published', 'client_report.withdrawn'])->orderBy('id')->pluck('action')->all())
        ->toBe(['client_report.written', 'client_report.published', 'client_report.withdrawn']);
});

it('lists only the figures of modules the plan included when prepared', function (array $modules, array $labels) {
    $figures = ClientReport::factory()->make()->figures;
    $figures['modules'] = $modules;
    $figures['current']['spend'] = $figures['previous']['spend'] = [];

    expect(array_column(ClientReports::lines($figures), 'label'))->toBe($labels);
})->with([
    'leads only' => [
        ['ads' => false, 'delivery' => false, 'social' => false, 'marketing' => false],
        ['Leads received', 'Leads accepted by the LMS', 'Leads approved', 'Leads disbursed', 'Requests open when prepared'],
    ],
    'everything, no ad spend recorded' => [
        ['ads' => true, 'delivery' => true, 'social' => true, 'marketing' => true],
        ['Leads received', 'Leads accepted by the LMS', 'Leads approved', 'Leads disbursed', 'Ad spend', 'Deliverables promised', 'Deliverables delivered', 'Deliverables overdue', 'Posts published', 'Marketing messages sent', 'Requests open when prepared'],
    ],
]);

it('adds SEO, website, engagement, review and creator figures, matching those modules\' reports', function () {
    $project = SeoProject::factory()->create(['workspace_id' => $this->workspace->id]);
    $rising = SeoKeyword::factory()->create(['seo_project_id' => $project->id]);
    $steady = SeoKeyword::factory()->create(['seo_project_id' => $project->id]);
    SeoKeyword::factory()->create(['seo_project_id' => $project->id]);
    SeoRanking::query()->create(['seo_keyword_id' => $rising->id, 'date' => '2026-10-31', 'position' => 14, 'source' => 'import']);
    SeoRanking::query()->create(['seo_keyword_id' => $rising->id, 'date' => '2026-11-28', 'position' => 2, 'source' => 'import']);
    SeoRanking::query()->create(['seo_keyword_id' => $rising->id, 'date' => '2026-12-05', 'position' => 30, 'source' => 'import']);
    SeoRanking::query()->create(['seo_keyword_id' => $steady->id, 'date' => '2026-11-10', 'position' => 7, 'source' => 'import']);

    $site = Website::factory()->create(['workspace_id' => $this->workspace->id]);
    $event = fn (string $at, string $type, string $visitor) => WebsiteEvent::query()->create(['website_id' => $site->id, 'occurred_at' => CarbonImmutable::parse($at, 'Asia/Kolkata')->utc(), 'event' => $type, 'visitor_id' => $visitor, 'session_id' => $visitor.'-s', 'path' => '/', 'device' => 'desktop']);
    $event('2026-11-01 00:10', 'page_view', 'v1');
    $event('2026-11-01 00:12', 'form_submit', 'v1');
    $event('2026-11-30 23:50', 'page_view', 'v2');
    $event('2026-10-31 23:50', 'page_view', 'v3');
    $event('2026-12-01 00:05', 'page_view', 'v4');

    $measuredPost = Publication::factory()->create(['workspace_id' => $this->workspace->id, 'status' => PublicationStatus::Published, 'published_at' => CarbonImmutable::parse('2026-11-12 10:00', 'Asia/Kolkata')->utc()]);
    Publication::factory()->create(['workspace_id' => $this->workspace->id, 'status' => PublicationStatus::Published, 'published_at' => CarbonImmutable::parse('2026-11-14 10:00', 'Asia/Kolkata')->utc()]);
    $octoberPost = Publication::factory()->create(['workspace_id' => $this->workspace->id, 'status' => PublicationStatus::Published, 'published_at' => CarbonImmutable::parse('2026-10-14 10:00', 'Asia/Kolkata')->utc()]);
    $figures = ['reach' => null, 'views' => null, 'likes' => null, 'comments' => null, 'shares' => null, 'saves' => null];
    PublicationInsight::factory()->create(['publication_id' => $measuredPost->id, 'as_of' => '2026-11-20', 'source' => InsightSource::Synced, ...$figures, 'reach' => 800, 'likes' => 10, 'comments' => 3, 'shares' => 2]);
    PublicationInsight::factory()->create(['publication_id' => $measuredPost->id, 'as_of' => '2026-12-10', ...$figures, 'reach' => 950, 'likes' => 40]);
    PublicationInsight::factory()->create(['publication_id' => $octoberPost->id, 'as_of' => '2026-10-20', ...$figures, 'likes' => 99]);
    SocialAccountInsight::factory()->create(['social_account_id' => $measuredPost->social_account_id, 'as_of' => '2026-11-28', 'followers' => 5400]);

    $source = ReputationSource::factory()->create(['workspace_id' => $this->workspace->id]);
    ReputationItem::factory()->create(['reputation_source_id' => $source->id, 'rating' => 5, 'sentiment' => Sentiment::Positive, 'published_at' => CarbonImmutable::parse('2026-11-03 10:00', 'Asia/Kolkata')->utc()]);
    ReputationItem::factory()->create(['reputation_source_id' => $source->id, 'rating' => 2, 'published_at' => CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Kolkata')->utc()]);
    ReputationItem::factory()->create(['reputation_source_id' => $source->id, 'rating' => 1, 'published_at' => CarbonImmutable::parse('2026-12-02 10:00', 'Asia/Kolkata')->utc()]);

    $campaign = CreatorCampaign::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Festive reels', 'starts_on' => '2026-10-15', 'ends_on' => null]);
    $collaboration = CreatorCollaboration::factory()->contracted('30000.00')->create(['creator_campaign_id' => $campaign->id]);
    CreatorDeliverable::factory()->published(['reach' => 12000, 'engagements' => 900])->create(['creator_collaboration_id' => $collaboration->id]);
    CreatorCampaign::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Ended in October', 'starts_on' => '2026-09-01', 'ends_on' => '2026-10-31']);

    $report = app(ClientReports::class)->prepare($this->workspace, CarbonImmutable::parse('2026-11-01', 'Asia/Kolkata'), $this->manager);
    $current = $report->fresh()->figures['current'];
    $previous = $report->fresh()->figures['previous'];
    [$from, $until] = [CarbonImmutable::parse('2026-11-01', 'Asia/Kolkata')->utc(), CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata')->utc()];
    $website = app(WebsiteAnalytics::class)->totals($site, $from, $until);
    $reviews = app(ReputationReport::class)->summary($from, $this->workspace->id, $until->subMicrosecond());
    $creators = app(CreatorCampaignReport::class)->summary($campaign);

    expect($current)->toMatchArray([
        'seo_keywords' => 3, 'seo_top_3' => 1, 'seo_top_10' => 2, 'seo_average_position' => 4.5,
        'website_visitors' => $website['visitors'], 'website_sessions' => $website['sessions'], 'website_page_views' => $website['page_views'], 'website_form_submissions' => $website['form_submissions'],
        'engagements' => 15, 'posts_measured' => 1, 'social_reach' => 800, 'followers' => 5400, 'social_as_of' => '2026-11-28', 'social_sources' => ['synced', 'entered'],
        'reviews' => $reviews['reviews'], 'average_rating' => $reviews['average_rating'], 'negative_items' => $reviews['negative'], 'response_rate' => $reviews['response_rate'],
    ])
        ->and($website)->toBe(['visitors' => 2, 'sessions' => 2, 'page_views' => 2, 'form_submissions' => 1])
        ->and($reviews)->toMatchArray(['reviews' => 2, 'average_rating' => 3.5, 'negative' => 1])
        ->and($current['creator_campaigns'])->toEqual([[
            'name' => 'Festive reels', 'currency' => 'INR', 'published' => $creators['published'], 'reach' => $creators['reach'], 'engagements' => $creators['engagements'],
            'leads' => $creators['leads'], 'qualified' => $creators['qualified'], 'cost' => $creators['cost'], 'cpql' => $creators['cpql'],
        ]])
        ->and($creators)->toMatchArray(['published' => 1, 'reach' => 12000, 'cost' => 30000.0])
        ->and($previous)->toMatchArray(['seo_top_3' => 0, 'seo_top_10' => 0, 'seo_average_position' => 14.0, 'website_page_views' => 1, 'engagements' => 99, 'social_reach' => null, 'followers' => null, 'reviews' => 0])
        ->and($previous)->not->toHaveKey('creator_campaigns');

    $lines = collect(ClientReports::lines($report->fresh()->figures))->keyBy('label');

    expect($lines['Keywords in the top 10 at month end'])->toMatchArray(['current' => '2', 'previous' => '0'])
        ->and($lines['Average rating'])->toMatchArray(['current' => '3.5', 'previous' => '—'])
        ->and($lines['Website form submissions'])->toMatchArray(['current' => '1', 'previous' => '0'])
        ->and($lines['Festive reels: reach to date'])->toMatchArray(['current' => '12,000', 'previous' => '—'])
        ->and($lines['Reach of those posts (latest figures)'])->toMatchArray(['current' => '800', 'previous' => '—'])
        ->and($lines['Followers at month end'])->toMatchArray(['current' => '5,400', 'previous' => '—'])
        ->and($lines['Where the social figures come from'])->toMatchArray([
            'current' => 'Read from the platforms and entered by the team from the platforms\' insights, latest 28 Nov 2026',
            'previous' => 'Entered by the team from the platforms\' insights, latest 20 Oct 2026',
        ]);
});

it('leaves the new modules out of a report the plan does not cover, and out of reports prepared before them', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $report = app(ClientReports::class)->prepare($this->workspace, CarbonImmutable::parse('2026-11-01', 'Asia/Kolkata'), $this->manager);
    $labels = collect(ClientReports::lines($report->fresh()->figures))->pluck('label');

    expect($report->fresh()->figures['current'])->not->toHaveKeys(['seo_keywords', 'website_visitors', 'reviews', 'creator_campaigns'])
        ->and($labels)->not->toContain('SEO keywords tracked')->not->toContain('Website visitors')->not->toContain('Reviews received');

    $older = ['modules' => ['ads' => true, 'delivery' => false, 'social' => true, 'marketing' => false], 'current' => ['received' => 1, 'spend' => [], 'cost_per_lead' => [], 'posts' => 2, 'open_requests' => 0], 'previous' => ['received' => 0, 'spend' => [], 'cost_per_lead' => [], 'posts' => 1, 'open_requests' => 0]];

    expect(collect(ClientReports::lines($older))->pluck('label')->all())->toBe(['Leads received', 'Leads accepted by the LMS', 'Leads approved', 'Leads disbursed', 'Ad spend', 'Posts published', 'Requests open when prepared']);
});
