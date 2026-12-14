<?php

use App\Enums\AdPlatform;
use App\Enums\LmsMilestone;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\Lead;
use App\Models\LeadSubmission;
use App\Models\Workspace;
use App\Services\Ads\AdPerformanceReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Kolkata'));
    $this->workspace = Workspace::factory()->create();
    $this->meta = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme Meta']);
    $this->google = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => AdPlatform::Google, 'name' => 'Acme Google', 'external_id' => '123-456-7890']);
    $this->report = app(AdPerformanceReport::class);
    $this->from = CarbonImmutable::parse('2026-12-01');
    $this->until = CarbonImmutable::parse('2026-12-14');
});

/**
 * A lead of the test workspace created by a submission with this
 * attribution; repeats can follow.
 */
function attributedLead(array $attribution, ?LmsMilestone $milestone = null, array $attributes = []): Lead
{
    $lead = Lead::factory()->create(['workspace_id' => test()->workspace->id, 'lms_milestone' => $milestone, ...$attributes]);
    $submission = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id, 'received_at' => $lead->received_at]);
    $submission->attribution()->create(['lead_id' => $lead->id, ...$attribution]);

    return $lead;
}

function campaignRow(iterable $rows, string $campaign): array
{
    return collect($rows)->firstWhere('campaign', $campaign);
}

it('works out cost per lead and per qualified lead for each campaign', function () {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->meta->id, 'date' => '2026-12-02', 'campaign_id' => '120001', 'campaign_name' => 'Home loan leads', 'spend' => 3000, 'clicks' => 300, 'impressions' => 10000]);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->meta->id, 'date' => '2026-12-03', 'campaign_id' => '120001', 'campaign_name' => 'Home loan leads', 'spend' => 1500, 'clicks' => 100, 'impressions' => 5000]);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->google->id, 'date' => '2026-12-02', 'campaign_key' => 'name:brand search', 'campaign_id' => null, 'campaign_name' => 'Brand Search', 'spend' => 1000]);

    attributedLead(['platform' => 'facebook', 'campaign_id' => '120001'], LmsMilestone::Approved);
    attributedLead(['platform' => 'instagram', 'campaign_id' => '120001'], LmsMilestone::Qualified);
    attributedLead(['platform' => 'facebook', 'campaign_id' => '120001'], LmsMilestone::Contacted);
    attributedLead(['utm_source' => 'google', 'utm_campaign' => 'brand search'], LmsMilestone::Qualified);
    attributedLead(['utm_source' => 'google', 'utm_campaign' => 'other campaign']);

    $rows = $this->report->campaigns($this->from, $this->until);

    expect(campaignRow($rows, 'Home loan leads'))->toMatchArray(['spend' => 4500.0, 'clicks' => 400, 'leads' => 3, 'qualified' => 2, 'cpl' => 1500.0, 'cpql' => 2250.0, 'ctr' => 2.67, 'cpc' => 11.25])
        ->and(campaignRow($rows, 'Brand Search'))->toMatchArray(['spend' => 1000.0, 'leads' => 1, 'qualified' => 1, 'cpl' => 1000.0, 'cpql' => 1000.0]);
    expect($this->report->totals($rows)->sole())->toMatchArray(['currency' => 'INR', 'spend' => 5500.0, 'leads' => 4, 'qualified' => 3, 'cpl' => 1375.0]);
});

it('counts a lead once, for the campaign that created it, received within the period and in the account\'s client', function () {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->meta->id, 'date' => '2026-12-02', 'campaign_id' => '120001', 'spend' => 1000]);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->meta->id, 'date' => '2026-12-02', 'campaign_key' => '120002', 'campaign_id' => '120002', 'campaign_name' => 'Retargeting', 'spend' => 500]);

    $lead = attributedLead(['campaign_id' => '120001']);
    $repeat = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id, 'is_duplicate' => true]);
    $repeat->attribution()->create(['lead_id' => $lead->id, 'campaign_id' => '120002']);
    attributedLead(['campaign_id' => '120001'], attributes: ['received_at' => CarbonImmutable::parse('2026-11-30 20:00', 'Asia/Kolkata')->utc()]);
    attributedLead(['campaign_id' => '120001'], attributes: ['received_at' => CarbonImmutable::parse('2026-12-01 00:30', 'Asia/Kolkata')->utc()]);
    attributedLead(['campaign_id' => '120001'], attributes: ['workspace_id' => Workspace::factory()->create()->id]);

    $rows = $this->report->campaigns($this->from, $this->until);

    expect(campaignRow($rows, 'Home loan leads')['leads'])->toBe(2)
        ->and(campaignRow($rows, 'Retargeting')['leads'])->toBe(0)
        ->and(campaignRow($rows, 'Retargeting')['cpl'])->toBeNull();
});

it('never adds up spend across currencies', function () {
    $usd = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'currency' => 'USD']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->meta->id, 'date' => '2026-12-02', 'spend' => 1000]);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $usd->id, 'date' => '2026-12-02', 'spend' => 50, 'currency' => 'USD']);

    expect($this->report->totals($this->report->campaigns($this->from, $this->until))->pluck('spend', 'currency')->all())->toBe(['INR' => 1000.0, 'USD' => 50.0]);
});

it('limits the report to a client or a platform', function () {
    $other = AdAccount::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->google->id, 'date' => '2026-12-02', 'campaign_name' => 'Brand Search', 'campaign_id' => 'g1']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $other->id, 'date' => '2026-12-02', 'campaign_name' => 'Elsewhere', 'campaign_id' => 'o1']);

    expect($this->report->campaigns($this->from, $this->until, $this->workspace->id)->pluck('campaign')->all())->toBe(['Brand Search'])
        ->and($this->report->campaigns($this->from, $this->until, platform: AdPlatform::Meta)->pluck('campaign')->all())->toBe(['Elsewhere']);
});
