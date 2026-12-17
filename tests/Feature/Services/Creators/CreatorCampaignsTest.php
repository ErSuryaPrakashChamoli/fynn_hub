<?php

use App\Enums\CreatorCampaignStatus;
use App\Enums\CreatorCollaborationStatus;
use App\Enums\CreatorDeliverableStatus;
use App\Enums\LmsMilestone;
use App\Models\AuditLog;
use App\Models\Creator;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadSubmission;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Creators\CreatorCampaignReport;
use App\Services\Creators\CreatorCampaigns;
use App\Services\Creators\CreatorContentReviews;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * A lead whose submissions carried the given UTM campaign and content, in
 * order; null for a submission without attribution.
 *
 * @param  list<array{0: string, 1: ?string}|null>  $touches
 */
function creatorLead(array $touches, ?LmsMilestone $milestone = null, ?Workspace $workspace = null): Lead
{
    $source = LeadSource::query()->first() ?? LeadSource::factory()->create();
    $lead = Lead::factory()->for($source, 'source')->create([
        'lms_milestone' => $milestone,
        ...($workspace === null ? [] : ['workspace_id' => $workspace->id]),
    ]);

    foreach ($touches as $index => $touch) {
        $submission = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $source->id, 'received_at' => now()->addMinutes($index)]);

        if ($touch !== null) {
            $submission->attribution()->create(['lead_id' => $lead->id, 'utm_source' => 'instagram', 'utm_medium' => 'creator', 'utm_campaign' => $touch[0], 'utm_content' => $touch[1]]);
        }
    }

    return $lead;
}

/**
 * Expect a refusal naming the given field.
 */
function expectRefused(Closure $operation, string $field): void
{
    try {
        $operation();
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);

        return;
    }

    test()->fail("Expected a refusal on {$field}.");
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->member = User::factory()->create();
    $this->campaigns = app(CreatorCampaigns::class);
});

it('makes tracking codes from names and numbers them when taken', function () {
    $taken = ['diwali-gold-loans', 'diwali-gold-loans-2'];

    expect(CreatorCampaigns::code('Diwali: Gold Loans!', fn (string $code): bool => in_array($code, $taken, true)))->toBe('diwali-gold-loans-3')
        ->and(CreatorCampaigns::code('@Priya.Sharma_Finance', fn (): bool => false))->toBe('priya-sharma-finance')
        ->and(strlen(CreatorCampaigns::code(str_repeat('very long name ', 10), fn (): bool => false)))->toBeLessThanOrEqual(40)
        ->and(CreatorCampaigns::code('!!!', fn (): bool => false))->toBe('creator');

    CreatorCampaign::factory()->create(['tracking_code' => 'festive-offers']);

    expect($this->campaigns->campaignCode('Festive offers'))->toBe('festive-offers-2');
});

it('adds creators to a campaign with their own tracking code, once each', function () {
    $campaign = CreatorCampaign::factory()->create();
    $priya = Creator::factory()->create(['handle' => 'priya.saves']);

    $collaboration = $this->campaigns->addCreator($campaign, $priya, ['fee' => '25000', 'terms' => 'One reel, one story'], $this->member);

    expect($collaboration)
        ->status->toBe(CreatorCollaborationStatus::Shortlisted)
        ->tracking_code->toBe('priya-saves')
        ->fee->toBe('25000.00')
        ->workspace_id->toBe($campaign->workspace_id)
        ->and(AuditLog::query()->where('action', 'creator_campaign.creator_added')->count())->toBe(1);

    expectRefused(fn () => $this->campaigns->addCreator($campaign, $priya), 'creator_id');
    expectRefused(fn () => $this->campaigns->addCreator($campaign, Creator::factory()->create(), ['tracking_code' => 'priya-saves']), 'tracking_code');
    expectRefused(fn () => $this->campaigns->addCreator($campaign, Creator::factory()->create(), ['tracking_code' => 'Not valid!']), 'tracking_code');
    expectRefused(fn () => $this->campaigns->addCreator($campaign, Creator::factory()->create(['is_active' => false])), 'creator_id');
    expectRefused(fn () => $this->campaigns->addCreator($campaign, Creator::factory()->create(), ['fee' => '-5']), 'fee');

    $campaign->update(['status' => CreatorCampaignStatus::Completed]);

    expectRefused(fn () => $this->campaigns->addCreator($campaign->fresh(), Creator::factory()->create()), 'campaign');
});

it('signs a creator only with the agreed fee and a signing date that has passed', function () {
    $collaboration = CreatorCollaboration::factory()->create();

    expectRefused(fn () => $this->campaigns->changeCollaborationStatus($collaboration, CreatorCollaborationStatus::Contracted, ['signed_on' => '2026-12-10']), 'fee');
    expectRefused(fn () => $this->campaigns->changeCollaborationStatus($collaboration, CreatorCollaborationStatus::Contracted, ['fee' => '30000']), 'signed_on');
    expectRefused(fn () => $this->campaigns->changeCollaborationStatus($collaboration, CreatorCollaborationStatus::Contracted, ['fee' => '30000', 'signed_on' => '2026-12-16']), 'signed_on');
    expectRefused(fn () => $this->campaigns->changeCollaborationStatus($collaboration, CreatorCollaborationStatus::Completed), 'status');

    $this->campaigns->changeCollaborationStatus($collaboration, CreatorCollaborationStatus::Contracted, ['fee' => '30000', 'signed_on' => '2026-12-15', 'terms' => 'Two reels'], $this->member);

    expect($collaboration->fresh())
        ->status->toBe(CreatorCollaborationStatus::Contracted)
        ->fee->toBe('30000.00')
        ->signed_on->toDateString()->toBe('2026-12-15')
        ->terms->toBe('Two reels');
});

it('pays signed creators up to the agreed fee and keeps paid ones from being dropped', function () {
    $shortlisted = CreatorCollaboration::factory()->create(['fee' => '10000']);

    expectRefused(fn () => $this->campaigns->recordPayment($shortlisted, '5000', '2026-12-14'), 'amount');

    $signed = CreatorCollaboration::factory()->contracted('30000.00')->create();

    $this->campaigns->recordPayment($signed, '10000', '2026-12-14', $this->member);
    $this->campaigns->recordPayment($signed, '15000.50', '2026-12-15', $this->member);

    expect($signed->fresh())->amount_paid->toBe('25000.50')->paid_on->toDateString()->toBe('2026-12-15');

    expectRefused(fn () => $this->campaigns->recordPayment($signed, '5000', '2026-12-15'), 'amount');
    expectRefused(fn () => $this->campaigns->recordPayment($signed, '100', '2026-12-16'), 'paid_on');
    expectRefused(fn () => $this->campaigns->recordPayment($signed, '0', '2026-12-15'), 'amount');
    expectRefused(fn () => $this->campaigns->changeCollaborationStatus($signed->fresh(), CreatorCollaborationStatus::Cancelled), 'status');

    $unpaid = CreatorCollaboration::factory()->contracted()->create();

    expect($this->campaigns->changeCollaborationStatus($unpaid, CreatorCollaborationStatus::Cancelled)->status)->toBe(CreatorCollaborationStatus::Cancelled);
});

it('moves content to published through approval, with a public link', function () {
    $deliverable = $this->campaigns->addDeliverable(CreatorCollaboration::factory()->contracted()->create(), ['format' => 'reel', 'title' => 'Gold loan explainer', 'due_on' => '2026-12-20']);

    expect($deliverable->status)->toBe(CreatorDeliverableStatus::Planned)
        ->and($deliverable->platform->value)->toBe('instagram');

    expectRefused(fn () => $this->campaigns->publish($deliverable, 'https://www.instagram.com/reel/abc/', '2026-12-15'), 'published_url');
    expectRefused(fn () => $this->campaigns->changeDeliverableStatus($deliverable, CreatorDeliverableStatus::Approved), 'status');
    expectRefused(fn () => $this->campaigns->changeDeliverableStatus($deliverable, CreatorDeliverableStatus::Submitted), 'status');

    Storage::fake('local');
    scansAs(ScanResult::clean());
    Storage::disk('local')->put('creator-files/drafts/reel.mp4', 'video');
    $draft = app(CreatorContentReviews::class)->submit($deliverable, 'creator-files/drafts/reel.mp4', 'reel.mp4', null, $this->member);
    app(CreatorContentReviews::class)->review($draft, approve: true, note: null, actor: $this->member);

    expect($deliverable->refresh()->status)->toBe(CreatorDeliverableStatus::Approved);

    expectRefused(fn () => $this->campaigns->publish($deliverable, 'not a link', '2026-12-15'), 'published_url');
    expectRefused(fn () => $this->campaigns->publish($deliverable, 'https://www.instagram.com/reel/abc/', '2026-12-16'), 'published_on');

    $this->campaigns->publish($deliverable, 'https://www.instagram.com/reel/abc/', '2026-12-15', $this->member);

    expect($deliverable->fresh())->status->toBe(CreatorDeliverableStatus::Published)->published_url->toBe('https://www.instagram.com/reel/abc/')
        ->and($deliverable->status->nextStatuses())->toBe([]);
});

it('records late content and refuses content from creators who are not signed or have left', function () {
    $late = CreatorDeliverable::factory()->create(['status' => CreatorDeliverableStatus::Missed]);

    expect($this->campaigns->publish($late, 'https://youtu.be/abc', '2026-12-15')->status)->toBe(CreatorDeliverableStatus::Published);

    $unsigned = CreatorDeliverable::factory()->create([
        'creator_collaboration_id' => CreatorCollaboration::factory()->create(),
        'status' => CreatorDeliverableStatus::Approved,
    ]);

    expectRefused(fn () => $this->campaigns->publish($unsigned, 'https://youtu.be/abc', '2026-12-15'), 'published_url');
    expectRefused(fn () => $this->campaigns->addDeliverable(CreatorCollaboration::factory()->create(['status' => CreatorCollaborationStatus::Declined]), ['format' => 'post', 'title' => 'Post']), 'creator_collaboration_id');
});

it('keeps reported and verified figures apart, with how they were checked', function () {
    $planned = CreatorDeliverable::factory()->create();

    expectRefused(fn () => $this->campaigns->recordMetrics($planned, ['views' => 10], verified: false), 'metrics');

    $published = CreatorDeliverable::factory()->published()->create();

    $this->campaigns->recordMetrics($published, ['views' => '52000', 'reach' => '40000', 'engagements' => '3100', 'clicks' => ''], verified: false);

    expectRefused(fn () => $this->campaigns->recordMetrics($published, ['views' => 41000], verified: true), 'verification_note');
    expectRefused(fn () => $this->campaigns->recordMetrics($published, ['views' => '-1'], verified: true, note: 'Insights'), 'views');
    expectRefused(fn () => $this->campaigns->recordMetrics($published, ['views' => '1.5'], verified: true, note: 'Insights'), 'views');
    expectRefused(fn () => $this->campaigns->recordMetrics($published, [], verified: true, note: 'Insights'), 'metrics');

    $this->campaigns->recordMetrics($published, ['views' => 41000, 'reach' => 35000, 'engagements' => 2800, 'clicks' => 900], verified: true, note: 'Instagram insights shared on a call', actor: $this->member);

    expect($published->fresh())
        ->reported_views->toBe(52000)
        ->reported_clicks->toBeNull()
        ->verified_views->toBe(41000)
        ->verified_by_user_id->toBe($this->member->id)
        ->verification_note->toBe('Instagram insights shared on a call')
        ->isVerified()->toBeTrue();
});

it('moves campaigns through their stages and freezes closed ones', function () {
    $campaign = CreatorCampaign::factory()->create(['status' => CreatorCampaignStatus::Planning]);
    $collaboration = CreatorCollaboration::factory()->create(['creator_campaign_id' => $campaign->id]);

    expectRefused(fn () => $this->campaigns->changeCampaignStatus($campaign, CreatorCampaignStatus::Completed), 'status');

    $this->campaigns->changeCampaignStatus($campaign, CreatorCampaignStatus::Live);
    $this->campaigns->changeCampaignStatus($campaign, CreatorCampaignStatus::Completed, $this->member);

    expectRefused(fn () => $this->campaigns->changeCollaborationStatus($collaboration->fresh(), CreatorCollaborationStatus::Negotiating), 'campaign');

    $this->campaigns->changeCampaignStatus($campaign, CreatorCampaignStatus::Live);

    expect($this->campaigns->changeCollaborationStatus($collaboration->fresh(), CreatorCollaborationStatus::Negotiating)->status)->toBe(CreatorCollaborationStatus::Negotiating)
        ->and(AuditLog::query()->where('action', 'creator_campaign.status_changed')->count())->toBe(3);
});

it('counts leads by the codes on the submission that created them, preferring checked figures', function () {
    $campaign = CreatorCampaign::factory()->create(['tracking_code' => 'festive', 'budget' => '100000']);
    $priya = CreatorCollaboration::factory()->contracted('30000.00')->create(['creator_campaign_id' => $campaign->id, 'tracking_code' => 'priya']);
    $arjun = CreatorCollaboration::factory()->contracted('20000.00')->create(['creator_campaign_id' => $campaign->id, 'tracking_code' => 'arjun', 'amount_paid' => '5000']);
    $shortlisted = CreatorCollaboration::factory()->create(['creator_campaign_id' => $campaign->id, 'tracking_code' => 'meera', 'fee' => '15000']);

    CreatorDeliverable::factory()->published(['views' => 50000, 'reach' => 40000, 'engagements' => 4000, 'clicks' => 800])->create(['creator_collaboration_id' => $priya->id, 'verified_views' => 30000, 'verified_reach' => 20000, 'verified_engagements' => 1000, 'verified_clicks' => 500, 'verified_at' => now()]);
    CreatorDeliverable::factory()->published(['views' => 10000, 'reach' => 5000, 'engagements' => 500])->create(['creator_collaboration_id' => $priya->id]);
    CreatorDeliverable::factory()->create(['creator_collaboration_id' => $arjun->id]);

    creatorLead([['festive', 'priya']], LmsMilestone::Qualified);
    creatorLead([['FESTIVE', 'Priya']], LmsMilestone::Disbursed);
    creatorLead([['festive', 'priya']]);
    creatorLead([['festive', 'arjun']]);
    creatorLead([['festive', null]]);
    creatorLead([['festive', 'unknown-code']], LmsMilestone::Approved);
    creatorLead([null, ['festive', 'arjun']]);
    creatorLead([['brand-search', null], ['festive', 'priya']]);
    creatorLead([['festive', 'arjun']], workspace: Workspace::factory()->create());
    creatorLead([['festive-extra', 'priya']]);

    $report = app(CreatorCampaignReport::class);
    $rows = $report->creators($campaign)->keyBy(fn (array $row): string => $row['collaboration']->tracking_code);

    expect($rows['priya'])->toMatchArray([
        'cost' => 30000.0, 'content' => 2, 'published' => 2, 'verified' => 1,
        'views' => 40000, 'reach' => 25000, 'engagements' => 1500, 'clicks' => 500,
        'leads' => 3, 'qualified' => 2, 'cpl' => 10000.0, 'cpql' => 15000.0,
        'cost_per_thousand_views' => 750.0, 'engagement_rate' => 6.0,
    ])
        ->and($rows['arjun'])->toMatchArray(['cost' => 20000.0, 'paid' => 5000.0, 'published' => 0, 'leads' => 1, 'qualified' => 0, 'cpl' => 20000.0, 'cpql' => null, 'engagement_rate' => null])
        ->and($rows['meera'])->toMatchArray(['cost' => null, 'leads' => 0, 'cpl' => null]);

    expect($report->summary($campaign))->toMatchArray([
        'cost' => 50000.0, 'budget' => 100000.0, 'paid' => 5000.0, 'leads' => 6, 'qualified' => 3, 'untagged_leads' => 2,
        'cpl' => 8333.33, 'views' => 40000,
    ]);
});
