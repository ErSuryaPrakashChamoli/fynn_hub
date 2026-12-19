<?php

use App\Enums\AdPlatform;
use App\Enums\ApiClientKind;
use App\Enums\CampaignStatus;
use App\Enums\ConsentPurpose;
use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\ImportStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessagePurpose;
use App\Enums\OperatingMode;
use App\Enums\Plan;
use App\Enums\PublicationStatus;
use App\Enums\SeoAuditStatus;
use App\Enums\StatusHistoryKind;
use App\Enums\UserRole;
use App\Enums\WorkflowTrigger;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\AdAccounts\AdAccountResource;
use App\Filament\Resources\ReputationItems\ReputationItemResource;
use App\Jobs\ProcessLeadImport;
use App\Jobs\SendOutboundDelivery;
use App\Jobs\SendScheduledReport;
use App\Mail\ScheduledReport;
use App\Models\AdAccount;
use App\Models\AdPlatformConnection;
use App\Models\AdSpendSnapshot;
use App\Models\AiUsage;
use App\Models\AnalysisNote;
use App\Models\Asset;
use App\Models\AssetCollection;
use App\Models\AudienceSegment;
use App\Models\Campaign;
use App\Models\ClientDocument;
use App\Models\ClientReport;
use App\Models\ClientRequest;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\ContentItem;
use App\Models\Creator;
use App\Models\CreatorCampaign;
use App\Models\CreditNote;
use App\Models\Deliverable;
use App\Models\DistributionDecision;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadSource;
use App\Models\LeadSubmission;
use App\Models\LmsEmployee;
use App\Models\MarketingMessage;
use App\Models\Membership;
use App\Models\MetaConnection;
use App\Models\Organization;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Models\Publication;
use App\Models\ReportSchedule;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\SeoAudit;
use App\Models\SeoProject;
use App\Models\ServiceAgreement;
use App\Models\SocialAccount;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\Workspace;
use App\Services\Ads\AdPerformanceReport;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiReply;
use App\Services\Consent\ConsentLedger;
use App\Services\Content\ContentWorkflow;
use App\Services\Creators\CreatorCampaignReport;
use App\Services\Creators\CreatorCampaigns;
use App\Services\Delivery\DeliveryPlanner;
use App\Services\Delivery\DeliveryReport;
use App\Services\Distribution\LeadDistributor;
use App\Services\Finance\CreditNotes;
use App\Services\Finance\Invoicing;
use App\Services\Finance\TimeTracker;
use App\Services\Imports\LeadImportManager;
use App\Services\Leads\LeadTimeline;
use App\Services\Marketing\AudienceResolver;
use App\Services\Marketing\CampaignManager;
use App\Services\Marketing\Workflows\WorkflowEngine;
use App\Services\Outbound\DeliveryProcessor;
use App\Services\Platform\UsageMeter;
use App\Services\Privacy\PersonalDataRequests;
use App\Services\Reports\LeadReport;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportScheduler;
use App\Services\Reputation\Reputation;
use App\Services\Security\IssuedCredentials;
use App\Services\Seo\SeoProjects;
use App\Services\Social\PublishingEngine;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantOwnershipException;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $this->other = Organization::factory()->create(['name' => 'Other Lending Co']);
    TenantContext::run($this->other, fn () => $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]));
});

function partnerClientOf(Organization $organization): IssuedCredentials
{
    return TenantContext::run($organization, function (): IssuedCredentials {
        $source = LeadSource::findByCode('dsa');
        $source->update(['is_active' => true]);

        return issueApiClient(ApiClientKind::Partner, $source);
    });
}

it('keeps the same customer as separate contacts and leads in each organization', function () {
    signedRequest(partnerClientOf($this->organization), 'POST', '/api/v1/leads', jsonFixture('partner/lead'), ['Idempotency-Key' => 'DSA-1'])->assertCreated();
    signedRequest(partnerClientOf($this->other), 'POST', '/api/v1/leads', jsonFixture('partner/lead'), ['Idempotency-Key' => 'DSA-1'])
        ->assertCreated()
        ->assertJson(['duplicate' => false]);

    foreach ([$this->organization, $this->other] as $organization) {
        TenantContext::run($organization, function () use ($organization): void {
            expect(Lead::query()->sole()->organization_id)->toBe($organization->id)
                ->and(Contact::query()->sole()->organization_id)->toBe($organization->id)
                ->and(Lead::query()->sole()->source->organization_id)->toBe($organization->id);
        });
    }
});

it('does not let an API client read another organization\'s lead', function () {
    $website = issueApiClient(ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website));
    signedRequest($website, 'POST', '/api/v1/website/leads', jsonFixture('website/enquiry'))->assertCreated();
    $lead = TenantContext::run($this->organization, fn (): Lead => Lead::query()->sole());

    $otherWebsite = TenantContext::run($this->other, fn (): IssuedCredentials => issueApiClient(ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website)));

    signedRequest($otherWebsite, 'GET', '/api/v1/leads/'.$lead->central_lead_id)->assertNotFound();
    signedRequest($otherWebsite, 'GET', '/api/v1/leads/lookup?external_id='.urlencode('fynnedge:enquiry:01JF4Q8Z3K7M2N5P6R8S9T0V1W'))->assertNotFound();
    signedRequest($website, 'GET', '/api/v1/leads/'.$lead->central_lead_id)->assertOk();
});

it('treats API keys of a suspended organization as invalid', function () {
    $client = partnerClientOf($this->other);
    $this->other->update(['status' => 'suspended']);

    signedRequest($client, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertUnauthorized();
    expect(TenantContext::run($this->other, fn (): int => Lead::query()->count()))->toBe(0);
});

it('does not open another organization in the admin panel, even by URL', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreignLead = TenantContext::run($this->other, fn (): Lead => Lead::factory()->create());

    $this->actingAs($member)
        ->get(route('filament.admin.resources.leads.index', ['tenant' => $this->other]))
        ->assertNotFound();

    $this->actingAs($member)
        ->get(route('filament.admin.resources.leads.view', ['tenant' => $this->organization, 'record' => $foreignLead]))
        ->assertNotFound();
});

it('lists only the current organization\'s leads in the admin panel', function () {
    $member = User::factory()->role(UserRole::Operations, $this->organization)->create();
    $mine = Lead::factory()->create(['customer_name' => 'Mine Customer']);
    TenantContext::run($this->other, fn (): Lead => Lead::factory()->create(['customer_name' => 'Foreign Customer']));

    $this->actingAs($member)
        ->get(route('filament.admin.resources.leads.index', ['tenant' => $this->organization]))
        ->assertOk()
        ->assertSee($mine->customer_name)
        ->assertDontSee('Foreign Customer');
});

it('limits a member with selected workspaces to those workspaces', function () {
    $clientWorkspace = Workspace::factory()->create(['name' => 'Acme Loans']);
    $member = User::factory()->role(UserRole::Operations, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$clientWorkspace->id]);

    Lead::factory()->create(['customer_name' => 'Visible Customer', 'workspace_id' => $clientWorkspace->id]);
    Lead::factory()->create(['customer_name' => 'Hidden Customer']);

    $this->actingAs($member)
        ->get(route('filament.admin.resources.leads.index', ['tenant' => $this->organization]))
        ->assertOk()
        ->assertSee('Visible Customer')
        ->assertDontSee('Hidden Customer');
});

it('refuses to create a record for another organization while a tenant is set', function () {
    expect(fn () => Lead::factory()->create(['organization_id' => $this->other->id]))
        ->toThrow(TenantOwnershipException::class);
});

it('delivers each organization\'s leads to its own LMS only', function () {
    connectLms(attributes: ['base_url' => 'https://lms-mine.example.test']);
    TenantContext::run($this->other, fn () => connectLms(attributes: ['base_url' => 'https://lms-other.example.test', 'api_key' => 'other-key']));

    $delivery = TenantContext::run($this->other, fn () => app(LeadDistributor::class)->queue(Lead::factory()->create()));

    Http::fake(['*' => Http::response(['accepted' => true, 'lms_record_type' => 'ai_customer_record', 'lms_record_id' => '1', 'warnings' => []], 201)]);

    TenantContext::set($this->organization);
    (new SendOutboundDelivery($delivery->id))->handle(app(DeliveryProcessor::class));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://lms-other.example.test/')
        && $request->hasHeader('Authorization', 'Bearer other-key'));
    expect(TenantContext::id())->toBe($this->organization->id);
});

it('leaves a lead pending when its organization has no LMS connection, whatever other tenants have', function () {
    TenantContext::run($this->other, fn () => connectLms());
    Http::fake();

    $delivery = app(LeadDistributor::class)->queue(Lead::factory()->create());
    app(DeliveryProcessor::class)->process($delivery->id);

    Http::assertNothingSent();
});

it('limits report figures to a restricted member\'s workspaces', function () {
    $clientWorkspace = Workspace::factory()->create();
    app(LeadDistributor::class)->queue(Lead::factory()->create(['workspace_id' => $clientWorkspace->id]));
    app(LeadDistributor::class)->queue(Lead::factory()->create());
    $filters = new ReportFilters(now()->subDay()->toImmutable(), now()->addDay()->toImmutable());

    expect(app(LeadReport::class)->deliveryPerformance($filters)->sum('total'))->toBe(2);

    TenantContext::restrictToWorkspaces([$clientWorkspace->id]);

    expect(app(LeadReport::class)->deliveryPerformance($filters)->sum('total'))->toBe(1)
        ->and(app(LeadReport::class)->totals($filters)['received'])->toBe(1);
});

it('does not open another organization\'s spreadsheet import or show it in the list', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, fn (): LeadImport => LeadImport::factory()->create(['file_name' => 'foreign-leads.csv']));

    $this->actingAs($member)
        ->get(route('filament.admin.resources.lead-imports.index', ['tenant' => $this->organization]))
        ->assertOk()
        ->assertDontSee('foreign-leads.csv');

    $this->actingAs($member)
        ->get(route('filament.admin.resources.lead-imports.view', ['tenant' => $this->organization, 'record' => $foreign]))
        ->assertNotFound();
});

it('imports a spreadsheet into the organization that uploaded it, whatever tenant the worker had', function () {
    Storage::fake('local');
    Storage::disk('local')->put('lead-imports/other.csv', "Name,Mobile\nAsha Verma,9876543210\n");
    $import = TenantContext::run($this->other, fn (): LeadImport => LeadImport::factory()->create([
        'lead_source_id' => LeadSource::findByCode('manual_import')->id,
        'file_path' => 'lead-imports/other.csv',
        'status' => ImportStatus::Queued,
    ]));

    (new ProcessLeadImport($import->id))->handle(app(LeadImportManager::class));

    expect(Lead::query()->count())->toBe(0)
        ->and(TenantContext::run($this->other, fn (): int => Lead::query()->count()))->toBe(1)
        ->and(TenantContext::run($this->other, fn (): int => $import->refresh()->created_rows))->toBe(1);
});

it('reads consent only within the organization', function () {
    $foreign = TenantContext::run($this->other, fn (): ConsentRecord => ConsentRecord::factory()->withdrawn()->create());

    expect(app(ConsentLedger::class)->current($foreign->contact_id, ConsentPurpose::LeadContact))->toBeNull();
});

it('does not open another organization\'s prospects, client requests or documents', function () {
    $this->organization->update(['operating_mode' => OperatingMode::Agency]);
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$prospect, $request, $document] = TenantContext::run($this->other, fn (): array => [
        Prospect::factory()->create(['company_name' => 'Foreign Prospect']),
        ClientRequest::factory()->create(['subject' => 'Foreign request']),
        ClientDocument::factory()->create(),
    ]);

    $this->actingAs($member)->get(route('filament.admin.resources.prospects.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign Prospect');
    $this->actingAs($member)->get(route('filament.admin.resources.prospects.view', ['tenant' => $this->organization, 'record' => $prospect]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.client-requests.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign request');
    $this->actingAs($member)->get(route('filament.admin.resources.client-requests.view', ['tenant' => $this->organization, 'record' => $request]))->assertNotFound();

    expect(ClientDocument::query()->find($document->id))->toBeNull();
});

it('shows a client user nothing when their access was never limited to a workspace', function () {
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::All)->create();
    Lead::factory()->create(['customer_name' => 'Any Customer']);

    $this->actingAs($client)
        ->get(route('filament.admin.resources.leads.index', ['tenant' => $this->organization]))
        ->assertOk()
        ->assertDontSee('Any Customer');
});

it('does not let a member limited to one client open another client\'s profile', function () {
    $mine = Workspace::factory()->create();
    $theirs = Workspace::factory()->create();
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$mine->id]);

    $this->actingAs($member)->get(route('filament.admin.resources.workspaces.view', ['tenant' => $this->organization, 'record' => $mine]))->assertOk();
    $this->actingAs($member)->get(route('filament.admin.resources.workspaces.view', ['tenant' => $this->organization, 'record' => $theirs]))->assertNotFound();
});

it('does not open or plan another organization\'s agreements and deliverables', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$agreement, $deliverable] = TenantContext::run($this->other, fn (): array => [
        ServiceAgreement::factory()->create(['package_name' => 'Foreign package']),
        Deliverable::factory()->create(['title' => 'Foreign deliverable']),
    ]);

    $this->actingAs($member)->get(route('filament.admin.resources.service-agreements.view', ['tenant' => $this->organization, 'record' => $agreement]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.deliverables.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign deliverable');
    $this->actingAs($member)->get(route('filament.admin.resources.deliverables.view', ['tenant' => $this->organization, 'record' => $deliverable]))->assertNotFound();

    expect(fn () => app(DeliveryPlanner::class)->planMonth($agreement, now()))->toThrow(ModelNotFoundException::class)
        ->and(app(DeliveryReport::class)->byClient(now()))->toBeEmpty();
});

it('does not open another organization\'s content, assets or collections', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$item, $asset] = TenantContext::run($this->other, fn (): array => [
        ContentItem::factory()->create(['title' => 'Foreign content']),
        Asset::factory()->withVersion()->create(['title' => 'Foreign asset']),
        AssetCollection::factory()->create(['name' => 'Foreign collection']),
    ]);

    $this->actingAs($member)->get(route('filament.admin.resources.content-items.view', ['tenant' => $this->organization, 'record' => $item]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.assets.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign asset');
    $this->actingAs($member)->get(route('filament.admin.resources.assets.view', ['tenant' => $this->organization, 'record' => $asset]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.asset-collections.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign collection');
    $this->actingAs($member)->get(route('filament.admin.pages.content-calendar', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign content');

    expect(fn () => app(ContentWorkflow::class)->submit($item, $member, 'Copy', []))->toThrow(ModelNotFoundException::class);
});

it('does not open, list or change another organization\'s social accounts and posts', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$account, $publication] = TenantContext::run($this->other, function (): array {
        $account = SocialAccount::factory()->create(['name' => 'Foreign account']);

        return [$account, Publication::factory()->create(['social_account_id' => $account->id, 'status' => PublicationStatus::AwaitingConfirmation])];
    });

    $this->actingAs($member)->get(route('filament.admin.resources.social-accounts.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign account');
    $this->actingAs($member)->get(route('filament.admin.resources.social-accounts.edit', ['tenant' => $this->organization, 'record' => $account]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.publications.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign account');

    expect(fn () => app(PublishingEngine::class)->confirm($publication, $member, 'https://example.test/post'))->toThrow(ModelNotFoundException::class)
        ->and(TenantContext::run($this->other, fn () => $publication->fresh()->status))->toBe(PublicationStatus::AwaitingConfirmation);
});

it('does not show or count another organization\'s ad accounts, spend or leads', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, function (): AdAccount {
        $account = AdAccount::factory()->create(['name' => 'Foreign ads']);
        AdSpendSnapshot::factory()->create(['ad_account_id' => $account->id, 'campaign_name' => 'Foreign campaign']);

        return $account;
    });

    $this->actingAs($member)->get(route('filament.admin.resources.ad-accounts.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign ads');
    $this->actingAs($member)->get(route('filament.admin.resources.ad-accounts.view', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.pages.cost-per-lead', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign campaign');

    expect(app(AdPerformanceReport::class)->campaigns(now()->subMonth()->toImmutable(), now()->toImmutable()))->toBeEmpty();
});

it('does not show, audit or import into another organization\'s SEO projects', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$project, $audit] = TenantContext::run($this->other, function (): array {
        $project = SeoProject::factory()->create(['name' => 'Foreign site']);

        return [$project, SeoAudit::query()->create(['seo_project_id' => $project->id, 'status' => SeoAuditStatus::Completed, 'max_pages' => 10])];
    });

    expect(fn () => app(SeoProjects::class)->requestAudit($project, $member))->toThrow(ModelNotFoundException::class)
        ->and(SeoAudit::query()->withoutGlobalScopes()->where('seo_project_id', $project->id)->count())->toBe(1);

    $this->actingAs($member)->get(route('filament.admin.resources.seo-projects.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign site');
    $this->actingAs($member)->get(route('filament.admin.resources.seo-projects.view', ['tenant' => $this->organization, 'record' => $project]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.seo-audits.view', ['tenant' => $this->organization, 'record' => $audit]))->assertNotFound();
});

it('keeps each organization\'s websites and visitor events to itself', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, fn (): Website => Website::factory()->create(['name' => 'Foreign website', 'domain' => 'foreign.test']));

    $this->call('POST', route('api.v1.collect.store'), server: ['HTTP_ORIGIN' => 'https://foreign.test', 'HTTP_USER_AGENT' => 'Mozilla/5.0'], content: json_encode([
        'site' => $foreign->site_key,
        'events' => [['type' => 'page_view', 'visitor' => 'visitor-0001', 'session' => 'session-0001', 'path' => '/foreign-page']],
    ]))->assertNoContent();

    expect(WebsiteEvent::query()->withoutGlobalScopes()->sole()->organization_id)->toBe($this->other->id)
        ->and(WebsiteEvent::query()->count())->toBe(0);

    $this->actingAs($member)->get(route('filament.admin.resources.websites.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign website');
    $this->actingAs($member)->get(route('filament.admin.resources.websites.view', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.pages.website-analytics', ['tenant' => $this->organization, 'website' => $foreign->id]))->assertOk()->assertDontSee('Foreign website')->assertDontSee('/foreign-page');
});

it('keeps each organization\'s campaigns, audiences and recipients to itself', function () {
    Mail::fake();
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, function (): Campaign {
        Lead::factory()->create(['customer_name' => 'Foreign customer']);

        return Campaign::factory()->create(['name' => 'Foreign campaign']);
    });
    $ours = Lead::factory()->create();
    $segment = AudienceSegment::factory()->create();

    expect(app(AudienceResolver::class)->recipients($segment)->pluck('contact_id')->all())->toBe([$ours->contact_id])
        ->and(fn () => app(CampaignManager::class)->schedule($foreign, null, $member))->toThrow(ValidationException::class)
        ->and(Campaign::query()->withoutGlobalScopes()->find($foreign->id)->status)->toBe(CampaignStatus::Draft);

    $this->actingAs($member)->get(route('filament.admin.resources.campaigns.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign campaign');
    $this->actingAs($member)->get(route('filament.admin.resources.campaigns.view', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.audience-segments.view', ['tenant' => $this->organization, 'record' => $foreign->audience_segment_id]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.message-templates.edit', ['tenant' => $this->organization, 'record' => $foreign->message_template_id]))->assertNotFound();
});

it('keeps scheduled reports, their sending and their recipients within the organization', function () {
    Mail::fake();
    Queue::fake();
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $outsider = User::factory()->role(UserRole::Owner, $this->other)->create();
    $foreign = TenantContext::run($this->other, fn (): ReportSchedule => ReportSchedule::factory()->create(['name' => 'Foreign report', 'next_run_at' => now()->subMinute(), 'recipient_user_ids' => [$outsider->id]]));
    $ours = ReportSchedule::factory()->create(['recipient_user_ids' => [$member->id, $outsider->id]]);

    $this->artisan('fynnhub:reports-send')->assertSuccessful();

    Queue::assertPushed(SendScheduledReport::class, 1);
    Queue::assertPushed(SendScheduledReport::class, fn (SendScheduledReport $job): bool => $job->scheduleId === $foreign->id && $job->organizationId === $this->other->id);

    expect(app(ReportScheduler::class)->send($ours, now()->toImmutable()))->toBe(1);
    Mail::assertSent(ScheduledReport::class, fn (ScheduledReport $mail): bool => $mail->hasTo($member->email));
    Mail::assertNotSent(ScheduledReport::class, fn (ScheduledReport $mail): bool => $mail->hasTo($outsider->email));

    $this->actingAs($member)->get(route('filament.admin.resources.report-schedules.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign report');
    $this->actingAs($member)->get(route('filament.admin.resources.report-schedules.edit', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
});

it('starts only an organization\'s own workflows for its leads', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, fn (): Workflow => Workflow::factory()->active()->create(['name' => 'Foreign workflow']));
    $ours = Workflow::factory()->active()->create();
    $lead = Lead::factory()->create();

    app(LeadTimeline::class)->record($lead, StatusHistoryKind::Intake, 'Lead received', null, 'received');

    expect(WorkflowRun::query()->withoutGlobalScopes()->pluck('workflow_id')->all())->toBe([$ours->id])
        ->and(app(WorkflowEngine::class)->enroll($lead, WorkflowTrigger::LeadReceived))->toBe([]);

    $this->actingAs($member)->get(route('filament.admin.resources.workflows.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign workflow');
    $this->actingAs($member)->get(route('filament.admin.resources.workflows.view', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
});

it('keeps another organization\'s brands, routing and messages off the report dashboards', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    TenantContext::run($this->other, function (): void {
        $campaign = Campaign::factory()->create(['name' => 'Foreign campaign']);
        $campaign->workspace->update(['name' => 'Foreign brand']);
        $lead = Lead::factory()->create(['workspace_id' => $campaign->workspace_id]);
        LmsEmployee::query()->create(['lms_employee_id' => 'X1', 'name' => 'Foreign employee']);
        DistributionDecision::query()->create(['lead_id' => $lead->id, 'strategy' => DistributionStrategy::Weighted, 'outcome' => DecisionOutcome::Confirmed, 'requested_lms_employee_id' => 'X1', 'decided_at' => now()]);
        MarketingMessage::query()->create(['workspace_id' => $lead->workspace_id, 'campaign_id' => $campaign->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'channel' => 'email', 'purpose' => MessagePurpose::Marketing, 'status' => MarketingMessageStatus::Sent, 'sent_at' => now()]);
    });

    $this->actingAs($member)->get(route('filament.admin.pages.clients-overview', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign brand');
    $this->actingAs($member)->get(route('filament.admin.pages.lead-routing', ['tenant' => $this->organization]))->assertOk()->assertSee('No routing decisions in this period.')->assertDontSee('Foreign employee');
    $this->actingAs($member)->get(route('filament.admin.pages.marketing-performance', ['tenant' => $this->organization]))->assertOk()->assertSee('No campaign messages in this period.')->assertDontSee('Foreign campaign');
});

it('keeps invoices, and their numbering, within each organization', function () {
    $billing = ['legal_name' => 'Seller', 'address' => 'Pune', 'tax_mode' => 'none', 'invoice_prefix' => 'INV', 'payment_terms_days' => 15];
    $this->organization->forceFill(['settings' => ['billing' => $billing]])->save();
    $this->other->forceFill(['settings' => ['billing' => $billing]])->save();
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, function (): Invoice {
        $invoicing = app(Invoicing::class);
        $invoicing->issue($invoicing->recalculate(Invoice::factory()->withLine()->create()), 15);

        return $invoicing->issue($invoicing->recalculate(Invoice::factory()->withLine()->create()), 15);
    });
    $ours = app(Invoicing::class)->issue(app(Invoicing::class)->recalculate(Invoice::factory()->withLine()->create()), 15);

    expect($foreign->number)->toBe('INV/'.now()->format('Y').'/0002')
        ->and($ours->number)->toBe('INV/'.now()->format('Y').'/0001');

    $this->actingAs($member)->get(route('filament.admin.resources.invoices.index', ['tenant' => $this->organization]))->assertOk()->assertSee($ours->number)->assertDontSee('/0002');
    $this->actingAs($member)->get(route('filament.admin.resources.invoices.view', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
});

it('keeps proposals and expenses within each organization', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$foreignProposal, $foreignExpense] = TenantContext::run($this->other, fn (): array => [
        Proposal::factory()->withLine()->create(['title' => 'Foreign proposal']),
        Expense::factory()->create(['description' => 'Foreign expense']),
    ]);
    $ourProposal = Proposal::factory()->withLine()->create(['title' => 'Our proposal']);
    $ourExpense = Expense::factory()->create(['description' => 'Our expense']);

    expect(TenantContext::run($this->organization, fn () => [Proposal::query()->pluck('id')->all(), Expense::query()->pluck('id')->all()]))
        ->toBe([[$ourProposal->id], [$ourExpense->id]]);

    $this->actingAs($member)->get(route('filament.admin.resources.proposals.index', ['tenant' => $this->organization]))->assertOk()->assertSee('Our proposal')->assertDontSee('Foreign proposal');
    $this->actingAs($member)->get(route('filament.admin.resources.proposals.view', ['tenant' => $this->organization, 'record' => $foreignProposal]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.expenses.index', ['tenant' => $this->organization]))->assertOk()->assertSee('Our expense')->assertDontSee('Foreign expense');
    $this->actingAs($member)->get(route('filament.admin.resources.expenses.edit', ['tenant' => $this->organization, 'record' => $foreignExpense]))->assertNotFound();
});

it('keeps time entries and team costs within each organization', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create(['name' => 'Our owner']);
    $foreignMember = User::factory()->role(UserRole::Owner, $this->other)->create(['name' => 'Foreign owner']);
    [$foreignEntry, $foreignClient] = TenantContext::run($this->other, fn (): array => [
        TimeEntry::factory()->create(['user_id' => $foreignMember->id, 'worked_on' => now()->toDateString(), 'description' => 'Foreign time']),
        Workspace::factory()->create(),
    ]);
    $ourEntry = TimeEntry::factory()->create(['user_id' => $member->id, 'description' => 'Our time']);

    expect(TenantContext::run($this->organization, fn (): array => TimeEntry::query()->pluck('id')->all()))->toBe([$ourEntry->id])
        ->and(fn () => TenantContext::run($this->organization, fn (): TimeEntry => app(TimeTracker::class)->log($foreignMember, ['worked_on' => now()->toDateString(), 'minutes' => 30])))
        ->toThrow(ValidationException::class)
        ->and(fn () => TenantContext::run($this->organization, fn (): TimeEntry => app(TimeTracker::class)->log($member, ['workspace_id' => $foreignClient->id, 'worked_on' => now()->toDateString(), 'minutes' => 30])))
        ->toThrow(ValidationException::class, 'Choose one of your clients');

    $this->actingAs($member)->get(route('filament.admin.pages.utilisation', ['tenant' => $this->organization]))->assertOk()->assertSee('Our owner')->assertDontSee('Foreign owner');
    $this->actingAs($member)->get(route('filament.admin.resources.time-entries.index', ['tenant' => $this->organization]))->assertOk()->assertSee('Our time')->assertDontSee('Foreign time');
    $this->actingAs($member)->get(route('filament.admin.pages.team-costs', ['tenant' => $this->organization]))->assertOk()->assertSee('Our owner')->assertDontSee('Foreign owner');
    expect($foreignEntry->fresh())->not->toBeNull();
});

it('handles privacy requests only for the organization\'s own people', function () {
    $owner = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$foreignLead, $foreignContact] = TenantContext::run($this->other, function (): array {
        $lead = Lead::factory()->create(['customer_name' => 'Foreign person']);

        return [$lead, $lead->contact];
    });

    expect(fn () => TenantContext::run($this->organization, fn (): array => app(PersonalDataRequests::class)->erase($foreignContact, $owner, 'Asked by email')))
        ->toThrow(ModelNotFoundException::class)
        ->and(TenantContext::run($this->other, fn (): ?string => $foreignLead->fresh()->customer_name))->toBe('Foreign person');

    $this->actingAs($owner)->get(route('filament.admin.resources.leads.view', ['tenant' => $this->organization, 'record' => $foreignLead]))->assertNotFound();
});

it('keeps credit notes, and their numbering, within each organization', function () {
    $billing = ['legal_name' => 'Seller', 'address' => 'Pune', 'tax_mode' => 'none', 'invoice_prefix' => 'INV', 'payment_terms_days' => 15];
    $this->organization->forceFill(['settings' => ['billing' => $billing]])->save();
    $this->other->forceFill(['settings' => ['billing' => $billing]])->save();
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, function (): CreditNote {
        $invoicing = app(Invoicing::class);
        $invoice = $invoicing->issue($invoicing->recalculate(Invoice::factory()->withLine(unitPrice: 1000)->create()), 15);
        app(CreditNotes::class)->issue($invoice, [$invoice->lines()->sole()->id => '100'], 'Foreign discount');

        return app(CreditNotes::class)->issue($invoice, [$invoice->lines()->sole()->id => '100'], 'Foreign discount');
    });
    $invoice = app(Invoicing::class)->issue(app(Invoicing::class)->recalculate(Invoice::factory()->withLine(unitPrice: 1000)->create()), 15);
    $ours = app(CreditNotes::class)->issue($invoice, [$invoice->lines()->sole()->id => '100'], 'Our discount');

    expect($foreign->number)->toBe('CN/'.now()->format('Y').'/0002')
        ->and($ours->number)->toBe('CN/'.now()->format('Y').'/0001');

    $this->actingAs($member)->get(route('filament.admin.resources.credit-notes.index', ['tenant' => $this->organization]))->assertOk()->assertSee('Our discount')->assertDontSee('Foreign discount');
    $this->actingAs($member)->get(route('filament.admin.resources.credit-notes.view', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
});

it('keeps creators, creator campaigns and their leads within each organization', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$foreignCreator, $foreignCampaign] = TenantContext::run($this->other, function (): array {
        $campaign = CreatorCampaign::factory()->create(['name' => 'Foreign campaign', 'tracking_code' => 'festive']);
        $lead = Lead::factory()->create(['workspace_id' => $campaign->workspace_id]);
        LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id])
            ->attribution()->create(['lead_id' => $lead->id, 'utm_campaign' => 'festive']);

        return [Creator::factory()->create(['name' => 'Foreign creator']), $campaign];
    });
    $ours = CreatorCampaign::factory()->create(['name' => 'Our campaign', 'tracking_code' => 'festive']);
    Creator::factory()->create(['name' => 'Our creator']);

    expect(app(CreatorCampaignReport::class)->summary($ours)['leads'])->toBe(0)
        ->and(fn () => app(CreatorCampaigns::class)->addCreator($ours, Creator::query()->findOrFail($foreignCreator->id)))->toThrow(ModelNotFoundException::class);

    $this->actingAs($member)->get(route('filament.admin.resources.creators.index', ['tenant' => $this->organization]))->assertOk()->assertSee('Our creator')->assertDontSee('Foreign creator');
    $this->actingAs($member)->get(route('filament.admin.resources.creators.view', ['tenant' => $this->organization, 'record' => $foreignCreator]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.creator-campaigns.index', ['tenant' => $this->organization]))->assertOk()->assertSee('Our campaign')->assertDontSee('Foreign campaign');
    $this->actingAs($member)->get(route('filament.admin.resources.creator-campaigns.view', ['tenant' => $this->organization, 'record' => $foreignCampaign]))->assertNotFound();
});

it('keeps review sources, reviews and their counts within each organization', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, fn (): ReputationItem => ReputationItem::factory()->create(['body' => 'Foreign review', 'response_due_at' => now()->subHour()]));
    $ours = ReputationItem::factory()->create(['body' => 'Our review']);

    expect(ReputationItemResource::getNavigationBadge())->toBeNull()
        ->and(fn () => app(Reputation::class)->record(ReputationSource::query()->findOrFail($foreign->reputation_source_id), ['body' => 'Sneaky']))->toThrow(ModelNotFoundException::class);

    $this->actingAs($member)->get(route('filament.admin.resources.reputation-items.index', ['tenant' => $this->organization]))->assertOk()->assertSee('Our review')->assertDontSee('Foreign review');
    $this->actingAs($member)->get(route('filament.admin.resources.reputation-items.view', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.reputation-items.view', ['tenant' => $this->organization, 'record' => $ours]))->assertOk();
});

it('keeps AI usage, its monthly count and the AI setting within each organization', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    aiAnswers(new AiReply('Thanks!', 'claude-opus-5-5', 500, 40));
    TenantContext::run($this->other, function (): void {
        switchOnAiDrafting();
        AiUsage::factory()->create(['model' => 'foreign-model']);
        app(UsageMeter::class)->increment(AiAssistant::UsageMetric, 5);
    });
    $this->organization->update(['plan' => Plan::Business]);

    expect(AiUsage::query()->count())->toBe(0)
        ->and(app(AiAssistant::class)->usedThisMonth($this->organization))->toBe(0)
        ->and(app(AiAssistant::class)->unavailableReason($this->organization->fresh()))->toBe('AI drafting is switched off in organization settings.');

    $this->actingAs($member)->get(route('filament.admin.resources.ai-usages.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('foreign-model');
});

it('keeps analysis notes, and the figures with them, within each organization', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $foreign = TenantContext::run($this->other, fn (): AnalysisNote => AnalysisNote::factory()->create(['title' => 'Foreign analysis']));
    $ours = AnalysisNote::factory()->create(['title' => 'Our analysis']);

    $this->actingAs($member)->get(route('filament.admin.resources.analysis-notes.index', ['tenant' => $this->organization]))->assertOk()->assertSee('Our analysis')->assertDontSee('Foreign analysis');
    $this->actingAs($member)->get(route('filament.admin.resources.analysis-notes.view', ['tenant' => $this->organization, 'record' => $foreign]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.analysis-notes.view', ['tenant' => $this->organization, 'record' => $ours]))->assertOk();
});

it('keeps connected LinkedIn members within each organization', function () {
    $member = User::factory()->role(UserRole::IntegrationAdmin, $this->organization)->create();
    $foreign = TenantContext::run($this->other, fn () => AdPlatformConnection::factory()->create(['name' => 'Foreign member']));

    $this->actingAs($member)->get(route('filament.admin.resources.ad-platform-connections.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign member');

    TenantContext::run($this->organization, function () use ($foreign): void {
        expect(AdPlatformConnection::optionsFor(AdPlatform::LinkedIn))->toBe([])
            ->and(fn () => AdAccountResource::sourceSettings(['source' => 'linkedin_api', 'external_id' => '508123456', 'ad_platform_connection_id' => $foreign->id], AdPlatform::LinkedIn))
            ->toThrow(ValidationException::class, 'Choose a LinkedIn member connected under Integrations → Ad platform accounts.');
    });
});

it('keeps monthly client reports, integration connections and Meta connections within each organization', function () {
    $member = User::factory()->role(UserRole::Owner, $this->organization)->create();
    [$report, $meta] = TenantContext::run($this->other, function (): array {
        connectLms()->update(['name' => 'Foreign LMS', 'base_url' => 'https://foreign-lms.example.test']);

        return [
            ClientReport::factory()->published()->create(['workspace_id' => Workspace::factory()->create(['name' => 'Foreign Client'])->id]),
            MetaConnection::factory()->create(['name' => 'Foreign Business']),
        ];
    });

    $this->actingAs($member)->get(route('filament.admin.resources.client-reports.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign Client');
    $this->actingAs($member)->get(route('filament.admin.resources.client-reports.view', ['tenant' => $this->organization, 'record' => $report]))->assertNotFound();
    $this->actingAs($member)->get(route('filament.admin.resources.integration-connections.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign LMS')->assertDontSee('foreign-lms.example.test');
    $this->actingAs($member)->get(route('filament.admin.resources.meta-connections.index', ['tenant' => $this->organization]))->assertOk()->assertDontSee('Foreign Business');
    $this->actingAs($member)->get(route('filament.admin.resources.meta-connections.view', ['tenant' => $this->organization, 'record' => $meta]))->assertNotFound();
});
