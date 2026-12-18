<?php

use App\Enums\LmsMilestone;
use App\Enums\MarketingChannelKind;
use App\Enums\MarketingMessageStatus;
use App\Enums\PublicationStatus;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadSubmission;
use App\Models\MarketingCampaign;
use App\Models\MarketingClick;
use App\Models\MarketingMessage;
use App\Models\Publication;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Marketing\CampaignLeadMatcher;
use App\Services\Marketing\CrossChannelCampaigns;
use App\Services\Marketing\CrossChannelReport;
use App\Services\Reports\LeadReport;
use App\Services\Reports\ReportFilters;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Kolkata'));
    $this->user = User::factory()->admin()->create();
    $this->workspace = Workspace::factory()->create();
    $this->account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme Meta']);
    $this->campaign = MarketingCampaign::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Diwali home loans',
        'starts_on' => '2026-12-01',
        'budget' => '20000',
        'outcome_value_fixed' => '2000',
        'outcome_value_percent' => '0.5',
    ]);
    $this->links = app(CrossChannelCampaigns::class);
});

/**
 * Spend of one ad on one day in the test account.
 */
function adSpend(string $date, string $adId, float $spend, int $impressions = 10000, int $clicks = 200, string $campaignId = '120001', ?AdAccount $account = null): void
{
    AdSpendSnapshot::factory()->create([
        'ad_account_id' => ($account ?? test()->account)->id, 'date' => $date, 'campaign_key' => $campaignId, 'campaign_id' => $campaignId, 'campaign_name' => 'Home loan leads',
        'adset_key' => '125001', 'adset_name' => 'Salaried', 'ad_key' => $adId, 'ad_name' => "Ad {$adId}", 'spend' => $spend, 'impressions' => $impressions, 'clicks' => $clicks,
    ]);
}

/**
 * A lead of the test client created by a submission with this attribution,
 * received on the given day (organization time).
 */
function campaignLead(array $attribution, ?LmsMilestone $milestone = null, string $receivedOn = '2026-12-05', ?float $disbursed = null): Lead
{
    $lead = Lead::factory()->create(['workspace_id' => test()->workspace->id, 'lms_milestone' => $milestone, 'received_at' => CarbonImmutable::parse($receivedOn.' 11:00', 'Asia/Kolkata')->utc()]);
    $submission = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id, 'received_at' => $lead->received_at]);
    $submission->attribution()->create(['lead_id' => $lead->id, ...$attribution]);

    if ($disbursed !== null) {
        LeadLmsState::query()->create(['lead_id' => $lead->id, 'disbursed_amount' => $disbursed, 'disbursed_at' => now()]);
    }

    return $lead;
}

function linkPart(MarketingChannelKind $kind, array $data): void
{
    test()->links->link(test()->campaign, $kind, $data, test()->user);
}

it('adds up spend, leads and disbursed loans of every part into cost, outcome value and ROAS', function () {
    adSpend('2026-11-30', '130001', 900);
    adSpend('2026-12-02', '130001', 3000, clicks: 300);
    adSpend('2026-12-03', '130002', 1000, impressions: 5000, clicks: 100);
    adSpend('2026-12-03', '130009', 700, campaignId: '120009');
    linkPart(MarketingChannelKind::AdCampaign, ['ad' => json_encode([$this->account->id, '120001', '', '']), 'budget' => '5000']);
    linkPart(MarketingChannelKind::Utm, ['utm_campaign' => 'diwali-offer']);

    campaignLead(['campaign_id' => '120001', 'adset_id' => '125001', 'ad_id' => '130001'], LmsMilestone::Disbursed, disbursed: 500000);
    campaignLead(['campaign_id' => '120001', 'adset_id' => '125001', 'ad_id' => '130001', 'utm_campaign' => 'diwali-offer'], LmsMilestone::Qualified);
    campaignLead(['utm_campaign' => 'Home loan leads', 'ad_name' => 'Ad 130002'], LmsMilestone::Approved);
    campaignLead(['utm_campaign' => 'Diwali-Offer'], LmsMilestone::Disbursed, disbursed: 100000);
    campaignLead(['campaign_id' => '120001'], receivedOn: '2026-11-30');
    campaignLead(['campaign_id' => '120009']);

    $report = app(CrossChannelReport::class);
    $summary = $report->summary($this->campaign);

    expect($summary)->toMatchArray([
        'from' => '2026-12-01', 'until' => '2026-12-14',
        'ad_spend' => 4000.0, 'creator_cost' => 0.0, 'total_cost' => 4000.0, 'budget_used' => 20.0,
        'impressions' => 15000, 'clicks' => 400, 'ctr' => 2.67, 'cpc' => 10.0,
        'leads' => 4, 'qualified' => 4, 'outcomes' => 2, 'disbursed' => 600000.0,
        'outcome_value' => 7000.0, 'roas' => 1.75, 'cpl' => 1000.0, 'cost_per_outcome' => 2000.0, 'notes' => [],
    ]);
    expect($report->channels($this->campaign)->map(fn (array $row): array => [$row['kind'], $row['label'], $row['spend'], $row['budget_used'], $row['leads'], $row['outcomes']])->all())
        ->toBe([
            [MarketingChannelKind::AdCampaign, 'Home loan leads', 4000.0, 80.0, 3, 1],
            [MarketingChannelKind::Utm, 'diwali-offer', null, null, 1, 1],
        ]);
    expect($report->ads($this->campaign)->map(fn (array $row): array => [$row['ad'], $row['ad_set'], $row['spend'], $row['leads'], $row['qualified'], $row['cpl']])->all())
        ->toBe([
            ['Ad 130001', 'Salaried', 3000.0, 2, 2, 1500.0],
            ['Ad 130002', 'Salaried', 1000.0, 1, 1, 1000.0],
        ]);
});

it('narrows reports to the leads the campaign\'s report counts, within the range asked', function () {
    adSpend('2026-12-02', '130001', 1000);
    linkPart(MarketingChannelKind::AdCampaign, ['ad' => json_encode([$this->account->id, '120001', '', ''])]);
    linkPart(MarketingChannelKind::Utm, ['utm_campaign' => 'diwali-offer']);
    $counted = [campaignLead(['campaign_id' => '120001']), campaignLead(['utm_campaign' => 'Diwali-Offer'])];
    $counted[0]->update(['received_at' => CarbonImmutable::parse('2026-12-01 01:00', 'Asia/Kolkata')->utc()]);
    $counted[1]->update(['received_at' => CarbonImmutable::parse('2026-12-10 03:00', 'Asia/Kolkata')->utc()]);
    campaignLead(['campaign_id' => '120001'], receivedOn: '2026-11-30');
    $laterMatch = campaignLead(['campaign_id' => '120009'], receivedOn: '2026-12-03');
    LeadSubmission::factory()->create(['lead_id' => $laterMatch->id, 'lead_source_id' => $laterMatch->lead_source_id, 'received_at' => now()])->attribution()->create(['lead_id' => $laterMatch->id, 'utm_campaign' => 'diwali-offer']);
    Lead::factory()->create(['workspace_id' => $this->workspace->id, 'received_at' => CarbonImmutable::parse('2026-12-04 11:00', 'Asia/Kolkata')->utc()]);
    $elsewhere = Workspace::factory()->create();
    $otherClient = Lead::factory()->create(['workspace_id' => $elsewhere->id, 'received_at' => CarbonImmutable::parse('2026-12-04 11:00', 'Asia/Kolkata')->utc()]);
    LeadSubmission::factory()->create(['lead_id' => $otherClient->id, 'lead_source_id' => $otherClient->lead_source_id, 'received_at' => $otherClient->received_at])->attribution()->create(['lead_id' => $otherClient->id, 'utm_campaign' => 'diwali-offer']);
    $campaignLeads = fn (LeadReport $report, string $from, string $until): array => $report
        ->leads(ReportFilters::fromArray(['startDate' => $from, 'endDate' => $until, 'campaignId' => $this->campaign->id]))
        ->orderBy('id')
        ->pluck('id')
        ->all();
    $report = app(LeadReport::class);

    expect(app(CrossChannelReport::class)->summary($this->campaign)['leads'])->toBe(2)
        ->and($campaignLeads($report, '2026-12-05', '2026-12-14'))->toBe([$counted[1]->id])
        ->and($campaignLeads($report, '2026-11-01', '2026-12-14'))->toBe([$counted[0]->id, $counted[1]->id])
        ->and($report->totals(ReportFilters::fromArray(['campaignId' => 999999]))['received'])->toBe(0)
        ->and(app(CampaignLeadMatcher::class)->leadIds($this->campaign, ...ReportFilters::fromArray(['startDate' => '2026-12-05', 'endDate' => '2026-12-14'])->between()))->toBe([$counted[1]->id]);

    $this->campaign->update(['ends_on' => '2026-12-12']);

    expect($campaignLeads(app(LeadReport::class), '2026-11-01', '2026-12-05'))->toBe([$counted[0]->id])
        ->and(app(CampaignLeadMatcher::class)->leadIds($this->campaign, ...ReportFilters::fromArray(['startDate' => '2026-11-01', 'endDate' => '2026-12-05'])->between()))->toBe([$counted[0]->id]);

    $this->campaign->update(['ends_on' => '2026-12-09']);

    expect($campaignLeads(app(LeadReport::class), '2026-11-01', '2026-12-14'))->toBe([$counted[0]->id]);

    TenantContext::restrictToWorkspaces([$elsewhere->id]);

    expect($campaignLeads(app(LeadReport::class), '2026-11-01', '2026-12-14'))->toBe([]);
});

it('counts as outcomes only loans the LMS reports as disbursed', function () {
    adSpend('2026-12-02', '130001', 1000);
    linkPart(MarketingChannelKind::AdCampaign, ['ad' => json_encode([$this->account->id, '120001', '', ''])]);
    $approved = campaignLead(['campaign_id' => '120001'], LmsMilestone::Approved);
    LeadLmsState::query()->create(['lead_id' => $approved->id, 'approved_amount' => 800000, 'approved_at' => now()]);
    campaignLead(['campaign_id' => '120001'], LmsMilestone::Disbursed, disbursed: 200000);

    expect(app(CrossChannelReport::class)->summary($this->campaign))->toMatchArray(['leads' => 2, 'outcomes' => 1, 'disbursed' => 200000.0, 'outcome_value' => 3000.0, 'roas' => 3.0]);
});

it('matches ad sets and ads by id, by name only where the lead has no id, and always within their campaign', function () {
    adSpend('2026-12-02', '130001', 1000);
    linkPart(MarketingChannelKind::Ad, ['ad' => json_encode([$this->account->id, '120001', '125001', '130001'])]);

    campaignLead(['campaign_id' => '120001', 'ad_id' => '130001']);
    campaignLead(['campaign_name' => 'Home Loan Leads', 'adset_name' => 'salaried', 'ad_name' => 'AD 130001']);
    campaignLead(['campaign_id' => '120001', 'adset_id' => '125001', 'ad_id' => '130002', 'ad_name' => 'Ad 130001']);
    campaignLead(['campaign_id' => '120002', 'adset_id' => '125001', 'ad_id' => '130001']);

    expect(app(CrossChannelReport::class)->summary($this->campaign)['leads'])->toBe(2);
});

it('keeps spend in other currencies apart and applies the share of disbursed amounts only in the LMS currency', function () {
    $this->campaign->update(['currency' => 'USD', 'outcome_value_fixed' => null]);
    $usd = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'currency' => 'USD']);
    adSpend('2026-12-02', '130001', 1000);
    adSpend('2026-12-02', '140001', 50, campaignId: '120050', account: $usd);
    linkPart(MarketingChannelKind::AdCampaign, ['ad' => json_encode([$this->account->id, '120001', '', ''])]);
    linkPart(MarketingChannelKind::AdCampaign, ['ad' => json_encode([$usd->id, '120050', '', ''])]);
    campaignLead(['campaign_id' => '120001'], LmsMilestone::Disbursed, disbursed: 100000);

    expect(app(CrossChannelReport::class)->summary($this->campaign))->toMatchArray([
        'ad_spend' => 50.0,
        'other_currencies' => ['INR' => 1000.0],
        'outcomes' => 1,
        'outcome_value' => null,
        'roas' => null,
        'notes' => [
            'Spend and fees in INR are shown apart: they are not in USD and are not in the totals.',
            'The LMS reports disbursed amounts in INR, so the percentage of them is not counted for a campaign in USD.',
        ],
    ]);
});

it('counts the share of disbursed amounts when the organization\'s loans are in the campaign\'s currency', function () {
    $this->organization->update(['settings' => ['currency' => 'USD']]);
    $this->campaign->update(['currency' => 'USD', 'outcome_value_fixed' => null]);
    adSpend('2026-12-02', '130001', 1000);
    linkPart(MarketingChannelKind::AdCampaign, ['ad' => json_encode([$this->account->id, '120001', '', ''])]);
    campaignLead(['campaign_id' => '120001'], LmsMilestone::Disbursed, disbursed: 100000);

    expect(app(CrossChannelReport::class)->summary($this->campaign)['outcome_value'])->toBe(500.0);
});

it('adds creator fees, messages sent and clicked, and posts published', function () {
    $creators = CreatorCampaign::factory()->create(['workspace_id' => $this->workspace->id, 'tracking_code' => 'diwali-creators']);
    CreatorCollaboration::factory()->contracted('12000.00')->create(['creator_campaign_id' => $creators->id]);
    CreatorCollaboration::factory()->create(['creator_campaign_id' => $creators->id, 'fee' => '9000.00']);
    $messages = Campaign::factory()->create(['workspace_id' => $this->workspace->id]);
    campaignLead(['utm_campaign' => 'DIWALI-creators'], LmsMilestone::Qualified);
    $sent = function (MarketingMessageStatus $status) use ($messages): MarketingMessage {
        $recipient = Lead::factory()->create(['workspace_id' => $this->workspace->id, 'received_at' => CarbonImmutable::parse('2026-10-01')]);

        return MarketingMessage::query()->create(['workspace_id' => $this->workspace->id, 'campaign_id' => $messages->id, 'contact_id' => $recipient->contact_id, 'lead_id' => $recipient->id, 'channel' => 'email', 'purpose' => 'marketing', 'status' => $status, 'sent_at' => now()]);
    };
    $clicked = $sent(MarketingMessageStatus::Sent);
    $sent(MarketingMessageStatus::Sent);
    $sent(MarketingMessageStatus::Skipped);
    MarketingClick::query()->create(['workspace_id' => $this->workspace->id, 'marketing_message_id' => $clicked->id, 'url' => 'https://example.com', 'clicked_at' => now()]);
    MarketingClick::query()->create(['workspace_id' => $this->workspace->id, 'marketing_message_id' => $clicked->id, 'url' => 'https://example.com', 'clicked_at' => now()]);
    $item = ContentItem::factory()->create(['workspace_id' => $this->workspace->id]);
    Publication::factory()->create(['content_item_id' => $item->id, 'status' => PublicationStatus::Published]);
    Publication::factory()->create(['content_item_id' => $item->id]);

    linkPart(MarketingChannelKind::CreatorCampaign, ['creator_campaign_id' => $creators->id]);
    linkPart(MarketingChannelKind::MessageCampaign, ['campaign_id' => $messages->id]);
    linkPart(MarketingChannelKind::Content, ['content_item_id' => $item->id]);

    $report = app(CrossChannelReport::class);

    expect($report->summary($this->campaign))->toMatchArray(['ad_spend' => 0.0, 'creator_cost' => 12000.0, 'total_cost' => 12000.0, 'budget_used' => 60.0, 'leads' => 1, 'cpl' => 12000.0, 'roas' => null, 'messages_sent' => 2, 'messages_clicked' => 1, 'posts_published' => 1])
        ->and($report->channels($this->campaign)->pluck('detail')->all())->toBe(['Agreed creator fees', '2 sent, 1 clicked', '1 post published']);
});
