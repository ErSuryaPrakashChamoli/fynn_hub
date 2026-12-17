<?php

use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Enums\MarketingMessageStatus;
use App\Enums\Plan;
use App\Enums\PublicationStatus;
use App\Enums\RequestStatus;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\ClientRequest;
use App\Models\Lead;
use App\Models\LeadSubmission;
use App\Models\MarketingMessage;
use App\Models\Publication;
use App\Models\Workspace;
use App\Services\Platform\WorkspaceManager;
use App\Services\Reports\ClientOverviewReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Asia/Kolkata'));
    $this->main = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->other = Workspace::factory()->create(['name' => 'Zeta Motors']);
});

it('puts every client side by side for the month', function () {
    Lead::factory()->create(['workspace_id' => $this->main->id, 'distribution_status' => DistributionStatus::Delivered, 'lms_milestone' => LmsMilestone::Disbursed]);
    Lead::factory()->create(['workspace_id' => $this->main->id, 'distribution_status' => DistributionStatus::Delivered, 'lms_milestone' => LmsMilestone::Approved]);
    Lead::factory()->create(['workspace_id' => $this->main->id, 'received_at' => CarbonImmutable::parse('2026-11-30 23:00', 'Asia/Kolkata')->utc()]);
    Lead::factory()->create(['workspace_id' => $this->other->id]);
    $account = AdAccount::factory()->create(['workspace_id' => $this->main->id, 'currency' => 'INR']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $account->id, 'date' => '2026-12-10', 'spend' => 3000, 'campaign_name' => 'Winter loans']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $account->id, 'date' => '2026-11-30', 'spend' => 500, 'campaign_name' => 'Winter loans']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => AdAccount::factory()->create(['workspace_id' => $this->main->id, 'currency' => 'USD'])->id, 'date' => '2026-12-11', 'spend' => 100]);
    foreach (range(1, 2) as $index) {
        $attributed = Lead::factory()->create(['workspace_id' => $this->main->id, 'lms_milestone' => $index === 1 ? LmsMilestone::Qualified : null]);
        LeadSubmission::factory()->create(['lead_id' => $attributed->id, 'lead_source_id' => $attributed->lead_source_id, 'received_at' => $attributed->received_at])
            ->attribution()->create(['lead_id' => $attributed->id, 'campaign_name' => 'Winter loans']);
    }
    ClientRequest::factory()->create(['workspace_id' => $this->other->id]);
    ClientRequest::factory()->create(['workspace_id' => $this->other->id, 'status' => RequestStatus::Closed]);
    Publication::factory()->create(['workspace_id' => $this->other->id, 'status' => PublicationStatus::Published, 'published_at' => now()]);
    Publication::factory()->create(['workspace_id' => $this->other->id, 'status' => PublicationStatus::Published, 'published_at' => now()->subMonth()]);
    Publication::factory()->create(['workspace_id' => $this->other->id]);
    $lead = Lead::factory()->create(['workspace_id' => $this->other->id, 'received_at' => now()->subMonths(2)]);
    $message = fn (MarketingMessageStatus $status, ?CarbonImmutable $sentAt): MarketingMessage => MarketingMessage::query()->create(['workspace_id' => $this->other->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'channel' => 'email', 'purpose' => 'marketing', 'status' => $status, 'sent_at' => $sentAt]);
    $message(MarketingMessageStatus::Sent, CarbonImmutable::now());
    $message(MarketingMessageStatus::Sent, CarbonImmutable::now()->subMonth());
    $message(MarketingMessageStatus::Skipped, null);

    $rows = app(ClientOverviewReport::class)->rows(CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'))->keyBy('workspace');
    $main = $rows[$this->main->name];
    $other = $rows['Zeta Motors'];

    expect($main)->toMatchArray(['received' => 4, 'delivered' => 2, 'approved' => 2, 'disbursed' => 1, 'open_requests' => 0, 'messages' => 0, 'posts' => 0])
        ->and($main['spend'])->toBe(['INR' => 3000.0, 'USD' => 100.0])
        ->and($main['cost_per_lead'])->toBe(['INR' => 1500.0, 'USD' => null])
        ->and($main['cost_per_qualified_lead'])->toBe(['INR' => 3000.0, 'USD' => null])
        ->and($other)->toMatchArray(['received' => 1, 'spend' => [], 'open_requests' => 1, 'posts' => 1, 'messages' => 1]);
});

it('leaves out modules the plan does not include, and clients the member cannot see', function () {
    $this->organization->update(['plan' => Plan::Trial]);
    TenantContext::restrictToWorkspaces([$this->other->id]);
    $report = app(ClientOverviewReport::class);

    expect($report->modules())->toBe(['ads' => false, 'delivery' => false, 'social' => false, 'marketing' => false])
        ->and($report->rows(CarbonImmutable::now())->pluck('workspace')->all())->toBe(['Zeta Motors'])
        ->and(collect($report->rows(CarbonImmutable::now())->sole())->only(['posts', 'messages', 'committed', 'done', 'overdue', 'spend'])->all())->toBe(['spend' => [], 'committed' => null, 'done' => null, 'overdue' => null, 'posts' => null, 'messages' => null]);
});
