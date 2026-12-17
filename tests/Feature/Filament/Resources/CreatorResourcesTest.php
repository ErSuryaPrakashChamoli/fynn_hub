<?php

use App\Enums\AssetScanStatus;
use App\Enums\CreatorAudienceSource;
use App\Enums\CreatorBriefStatus;
use App\Enums\CreatorCampaignStatus;
use App\Enums\CreatorCollaborationStatus;
use App\Enums\CreatorDeliverableStatus;
use App\Enums\CreatorPlatform;
use App\Enums\LmsMilestone;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\CreatorCampaigns\Pages\CreateCreatorCampaign;
use App\Filament\Resources\CreatorCampaigns\Pages\ListCreatorCampaigns;
use App\Filament\Resources\CreatorCampaigns\Pages\ViewCreatorCampaign;
use App\Filament\Resources\CreatorCampaigns\RelationManagers\BriefFilesRelationManager;
use App\Filament\Resources\CreatorCampaigns\RelationManagers\ContentRelationManager;
use App\Filament\Resources\CreatorCampaigns\RelationManagers\CreatorsRelationManager;
use App\Filament\Resources\Creators\Pages\CreateCreator;
use App\Filament\Resources\Creators\Pages\EditCreator;
use App\Filament\Resources\Creators\RelationManagers\AudienceRelationManager;
use App\Filament\Resources\Creators\RelationManagers\ProfilesRelationManager;
use App\Models\Creator;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorDeliverable;
use App\Models\CreatorFile;
use App\Models\CreatorProfile;
use App\Models\Lead;
use App\Models\LeadSubmission;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Content\Scanning\ScanResult;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Home Loans']);
    $this->campaign = CreatorCampaign::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Festive offers', 'tracking_code' => 'festive', 'landing_url' => 'https://acme.test/offer?ref=x']);
});

it('keeps each creator once per platform, whatever way the handle is typed', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateCreator::class)
        ->fillForm(['name' => 'Priya Sharma', 'platform' => CreatorPlatform::Instagram->value, 'handle' => ' @Priya.Saves ', 'followers' => 52000, 'email' => 'priya@example.test', 'phone' => '9876543210'])
        ->call('create')
        ->assertHasNoFormErrors();

    $creator = Creator::query()->where('handle', 'priya.saves')->sole();

    expect($creator)->email->toBe('priya@example.test')->created_by_user_id->toBe($this->manager->id);

    Livewire::actingAs($this->manager)
        ->test(CreateCreator::class)
        ->fillForm(['name' => 'Copy', 'platform' => CreatorPlatform::Instagram->value, 'handle' => 'https://www.instagram.com/PRIYA.SAVES/'])
        ->call('create')
        ->assertHasFormErrors(['handle']);

    Livewire::actingAs($this->manager)
        ->test(CreateCreator::class)
        ->fillForm(['name' => 'Priya on YouTube', 'platform' => CreatorPlatform::YouTube->value, 'handle' => '@priya.saves'])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::actingAs($this->manager)
        ->test(EditCreator::class, ['record' => $creator->getRouteKey()])
        ->assertFormSet(['email' => 'priya@example.test', 'phone' => '9876543210'])
        ->fillForm(['followers' => 60000])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($creator->fresh())->followers->toBe(60000)->email->toBe('priya@example.test');
});

it('shows a creator\'s email and phone in full only to members who manage marketing', function () {
    $creator = Creator::factory()->create(['email' => 'priya@example.test', 'phone' => '9876543210']);

    $this->actingAs($this->manager)->get(route('filament.admin.resources.creators.view', ['record' => $creator]))
        ->assertOk()->assertSee(['priya@example.test', '9876543210']);

    $this->actingAs(User::factory()->role(UserRole::Analyst)->create())->get(route('filament.admin.resources.creators.view', ['record' => $creator]))
        ->assertOk()->assertSee(['pr***@example.test', '******3210'])->assertDontSee(['priya@example.test', '9876543210']);
});

it('creates a campaign in planning, with a tracking code from its name unless one is given', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateCreatorCampaign::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Festive Offers', 'currency' => 'inr', 'budget' => 50000])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(CreatorCampaign::query()->latest('id')->first())
        ->tracking_code->toBe('festive-offers')
        ->status->toBe(CreatorCampaignStatus::Planning)
        ->currency->toBe('INR');

    Livewire::actingAs($this->manager)
        ->test(CreateCreatorCampaign::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Again', 'currency' => 'INR', 'tracking_code' => 'FESTIVE'])
        ->call('create')
        ->assertHasFormErrors(['tracking_code']);

    Livewire::actingAs($this->manager)
        ->test(CreateCreatorCampaign::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Odd code', 'currency' => 'INR', 'tracking_code' => 'not_valid'])
        ->call('create')
        ->assertHasFormErrors(['tracking_code']);
});

it('adds, signs and pays a creator, giving them their own tracking link', function () {
    $creator = Creator::factory()->create(['name' => 'Priya Sharma', 'handle' => 'priya.saves']);
    $creators = fn () => Livewire::actingAs($this->manager)->test(CreatorsRelationManager::class, ['ownerRecord' => $this->campaign, 'pageClass' => ViewCreatorCampaign::class]);

    $creators()
        ->callAction(TestAction::make('addCreator')->table(), ['creator_id' => $creator->id, 'fee' => 30000])
        ->assertHasNoActionErrors()
        ->assertNotified('Priya Sharma added');

    $collaboration = CreatorCollaboration::query()->sole();

    $creators()
        ->assertTableColumnStateSet('tracking_code', 'https://acme.test/offer?ref=x&utm_source=instagram&utm_medium=creator&utm_campaign=festive&utm_content=priya-saves', $collaboration)
        ->assertActionHidden(TestAction::make('recordPayment')->table($collaboration))
        ->callAction(TestAction::make('changeStatus')->table($collaboration), ['status' => CreatorCollaborationStatus::Contracted->value, 'fee' => 28000, 'signed_on' => '2026-12-14', 'terms' => 'Two reels'])
        ->assertHasNoActionErrors();

    expect($collaboration->fresh())->status->toBe(CreatorCollaborationStatus::Contracted)->fee->toBe('28000.00')->terms->toBe('Two reels');

    $creators()
        ->callAction(TestAction::make('recordPayment')->table($collaboration), ['amount' => 30000, 'paid_on' => '2026-12-15'])
        ->assertHasActionErrors(['amount']);

    $creators()
        ->callAction(TestAction::make('recordPayment')->table($collaboration), ['amount' => 10000, 'paid_on' => '2026-12-15'])
        ->assertHasNoActionErrors();

    expect($collaboration->fresh()->amount_paid)->toBe('10000.00');

    $creators()
        ->callAction(TestAction::make('addCreator')->table(), ['creator_id' => Creator::factory()->create()->id, 'tracking_code' => 'priya-saves'])
        ->assertNotified('Not saved');

    expect(CreatorCollaboration::query()->count())->toBe(1);
});

it('follows content from plan to published, with reported and verified figures', function () {
    Storage::fake('local');
    scansAs(ScanResult::clean());
    $collaboration = CreatorCollaboration::factory()->contracted()->create(['creator_campaign_id' => $this->campaign->id]);
    $content = fn () => Livewire::actingAs($this->manager)->test(ContentRelationManager::class, ['ownerRecord' => $this->campaign, 'pageClass' => ViewCreatorCampaign::class]);

    $content()
        ->callAction(TestAction::make('plan')->table(), ['creator_collaboration_id' => $collaboration->id, 'title' => 'Reel: gold loan in 60 seconds', 'format' => 'reel', 'due_on' => '2026-12-20'])
        ->assertHasNoActionErrors();

    $deliverable = CreatorDeliverable::query()->sole();

    $content()
        ->assertActionHidden(TestAction::make('publish')->table($deliverable))
        ->assertActionHidden(TestAction::make('verifyFigures')->table($deliverable))
        ->assertActionHidden(TestAction::make('reviewDraft')->table($deliverable))
        ->callAction(TestAction::make('submitDraft')->table($deliverable), ['file' => UploadedFile::fake()->create('reel.mp4', 200, 'video/mp4'), 'note' => 'First cut'])
        ->assertHasNoActionErrors();
    $content()->callAction(TestAction::make('reviewDraft')->table($deliverable), ['decision' => 'approve'])
        ->assertHasNoActionErrors();
    $content()->callAction(TestAction::make('publish')->table($deliverable), ['published_url' => 'https://www.instagram.com/reel/abc/', 'published_on' => '2026-12-15'])
        ->assertHasNoActionErrors();

    expect($deliverable->fresh()->status)->toBe(CreatorDeliverableStatus::Published);

    $content()->callAction(TestAction::make('reportedFigures')->table($deliverable), ['views' => 50000, 'reach' => 40000, 'engagements' => 3000, 'clicks' => 900]);
    $content()->assertTableColumnStateSet('views', 50000, $deliverable)->assertSee('reported');

    $content()->callAction(TestAction::make('verifyFigures')->table($deliverable), ['views' => 40000, 'reach' => 32000, 'engagements' => 2400, 'clicks' => 700])
        ->assertHasActionErrors(['verification_note']);
    $content()->callAction(TestAction::make('verifyFigures')->table($deliverable), ['views' => 40000, 'reach' => 32000, 'engagements' => 2400, 'clicks' => 700, 'verification_note' => 'Insights shared on a call'])
        ->assertHasNoActionErrors();

    $content()
        ->assertTableColumnStateSet('views', 40000, $deliverable)
        ->assertSee('verified · reported +25%')
        ->assertActionHidden(TestAction::make('delete')->table($deliverable));
});

it('writes, approves and sends the brief, holding back files that fail the malware check', function () {
    Storage::fake('local');
    $collaboration = CreatorCollaboration::factory()->contracted()->create(['creator_campaign_id' => $this->campaign->id]);
    $page = fn () => Livewire::actingAs($this->manager)->test(ViewCreatorCampaign::class, ['record' => $this->campaign->getRouteKey()]);
    $files = fn () => Livewire::actingAs($this->manager)->test(BriefFilesRelationManager::class, ['ownerRecord' => $this->campaign->fresh(), 'pageClass' => ViewCreatorCampaign::class]);
    $creators = fn () => Livewire::actingAs($this->manager)->test(CreatorsRelationManager::class, ['ownerRecord' => $this->campaign->fresh(), 'pageClass' => ViewCreatorCampaign::class]);

    $page()
        ->assertActionHidden('approveBrief')
        ->callAction('brief', ['brief' => 'Explain gold loans in 60 seconds.', 'brief_disclosure' => '#ad'])
        ->assertNotified('Brief saved as version 1');

    scansAs(ScanResult::infected('Eicar-Test-Signature'));
    $files()
        ->callAction(TestAction::make('attach')->table(), ['file' => UploadedFile::fake()->create('rates.pdf', 50, 'application/pdf')])
        ->assertHasNoActionErrors();

    $infected = CreatorFile::query()->sole();

    expect($infected->scanStatus())->toBe(AssetScanStatus::Infected)
        ->and($this->campaign->fresh()->brief_version)->toBe(2);

    $files()->assertActionHidden(TestAction::make('download')->table($infected));
    $page()->callAction('approveBrief')->assertNotified('Not approved');
    $creators()->assertActionHidden(TestAction::make('sendBrief')->table($collaboration));

    scansAs(ScanResult::clean());
    $files()->callAction(TestAction::make('remove')->table($infected))->assertNotified('"rates.pdf" removed');
    $files()->callAction(TestAction::make('attach')->table(), ['file' => UploadedFile::fake()->create('guide.pdf', 50, 'application/pdf')]);
    $page()->callAction('approveBrief')->assertNotified('Version 4 of the brief approved');

    expect($this->campaign->fresh()->brief_status)->toBe(CreatorBriefStatus::Approved);

    $files()->callAction(TestAction::make('download')->table(CreatorFile::query()->sole()))->assertFileDownloaded('guide.pdf');
    $creators()
        ->assertTableColumnStateSet('brief_sent_version', 'Not sent', $collaboration)
        ->callAction(TestAction::make('sendBrief')->table($collaboration))
        ->assertNotified('Version 4 of the brief sent to '.$collaboration->creator->name);
    $creators()->assertActionHidden(TestAction::make('sendBrief')->table($collaboration));

    expect($collaboration->fresh()->brief_sent_version)->toBe(4);
});

it('sends a draft back for changes, and will not approve one with malware', function () {
    Storage::fake('local');
    $collaboration = CreatorCollaboration::factory()->contracted()->create(['creator_campaign_id' => $this->campaign->id]);
    $deliverable = CreatorDeliverable::factory()->create(['creator_collaboration_id' => $collaboration->id, 'title' => 'Gold loan reel']);
    $content = fn () => Livewire::actingAs($this->manager)->test(ContentRelationManager::class, ['ownerRecord' => $this->campaign, 'pageClass' => ViewCreatorCampaign::class]);

    scansAs(ScanResult::infected('Eicar-Test-Signature'));
    $content()
        ->callAction(TestAction::make('submitDraft')->table($deliverable), ['file' => UploadedFile::fake()->create('cut-1.mp4', 200, 'video/mp4')])
        ->assertNotified('Draft 1 of "Gold loan reel" uploaded');
    $content()
        ->assertActionHidden(TestAction::make('downloadDraft')->table($deliverable))
        ->callAction(TestAction::make('reviewDraft')->table($deliverable), ['decision' => 'approve'])
        ->assertNotified('Not approved');

    expect($deliverable->fresh()->status)->toBe(CreatorDeliverableStatus::Submitted);

    scansAs(ScanResult::clean());
    $content()->callAction(TestAction::make('submitDraft')->table($deliverable), ['file' => UploadedFile::fake()->create('cut-2.mp4', 200, 'video/mp4'), 'note' => 'Shorter intro']);
    $content()
        ->callAction(TestAction::make('reviewDraft')->table($deliverable), ['decision' => 'changes'])
        ->assertHasActionErrors(['review_note']);
    $content()
        ->callAction(TestAction::make('reviewDraft')->table($deliverable), ['decision' => 'changes', 'review_note' => 'Show the rate on screen'])
        ->assertHasNoActionErrors();

    expect($deliverable->fresh()->status)->toBe(CreatorDeliverableStatus::Planned);

    $content()
        ->assertActionHidden(TestAction::make('reviewDraft')->table($deliverable))
        ->assertActionHidden(TestAction::make('delete')->table($deliverable))
        ->callAction(TestAction::make('downloadDraft')->table($deliverable))
        ->assertFileDownloaded('cut-2.mp4');
    $content()
        ->mountAction(TestAction::make('drafts')->table($deliverable))
        ->assertMountedActionModalSee(['1 · cut-1.mp4', 'Infected', '2 · cut-2.mp4', 'Shorter intro', 'Changes requested', 'Show the rate on screen']);
});

it('adds a creator\'s other profiles and records their audience with the insights screenshot', function () {
    Storage::fake('local');
    scansAs(ScanResult::clean());
    $creator = Creator::factory()->create(['name' => 'Priya Sharma', 'handle' => 'priya.saves']);
    $rahul = Creator::factory()->create(['name' => 'Rahul Verma', 'handle' => 'rahul.saves']);
    $profiles = fn () => Livewire::actingAs($this->manager)->test(ProfilesRelationManager::class, ['ownerRecord' => $creator, 'pageClass' => EditCreator::class]);
    $audience = fn () => Livewire::actingAs($this->manager)->test(AudienceRelationManager::class, ['ownerRecord' => $creator, 'pageClass' => EditCreator::class]);

    $profiles()
        ->callAction(TestAction::make('addProfile')->table(), ['platform' => CreatorPlatform::YouTube->value, 'handle' => '@Priya.Saves', 'followers' => 9100])
        ->assertNotified('YouTube @priya.saves saved');
    $profiles()
        ->callAction(TestAction::make('addProfile')->table(), ['platform' => CreatorPlatform::Instagram->value, 'handle' => 'rahul.saves'])
        ->assertNotified('Not saved');

    $profile = CreatorProfile::query()->sole();

    expect($profile)->creator_id->toBe($creator->id)->followers->toBe(9100);

    Livewire::actingAs($this->manager)
        ->test(EditCreator::class, ['record' => $rahul->getRouteKey()])
        ->fillForm(['platform' => CreatorPlatform::YouTube->value, 'handle' => 'priya.saves'])
        ->call('save')
        ->assertHasFormErrors(['handle']);

    $data = ['profile' => 'youtube|priya.saves', 'as_of' => '2026-12-14', 'source' => CreatorAudienceSource::InsightsScreenshot->value, 'followers' => 9400, 'female_percent' => 58, 'male_percent' => 41, 'age_bands' => ['18-24' => 35, '25-34' => 50]];

    $audience()
        ->callAction(TestAction::make('recordAudience')->table(), $data)
        ->assertHasActionErrors(['evidence']);
    $audience()
        ->callAction(TestAction::make('recordAudience')->table(), [...$data, 'evidence' => UploadedFile::fake()->image('insights.png')])
        ->assertHasNoActionErrors()
        ->assertNotified('Audience recorded');

    $report = $creator->audienceReports()->sole();

    expect($report)->source->toBe(CreatorAudienceSource::InsightsScreenshot)->followers->toBe(9400)
        ->and($report->evidence->file_name)->toBe('insights.png')
        ->and($profile->fresh()->followers)->toBe(9400);

    $audience()
        ->assertSee(['YouTube @priya.saves', '58% women', '25-34: 50%'])
        ->callAction(TestAction::make('downloadEvidence')->table($report))
        ->assertFileDownloaded('insights.png');
});

it('shows what the campaign cost against the leads it brought', function () {
    $collaboration = CreatorCollaboration::factory()->contracted('30000.00')->create(['creator_campaign_id' => $this->campaign->id, 'tracking_code' => 'priya']);
    CreatorDeliverable::factory()->published(['views' => 60000, 'reach' => 50000, 'engagements' => 5000])->create(['creator_collaboration_id' => $collaboration->id]);

    foreach ([LmsMilestone::Qualified, null, null] as $milestone) {
        $lead = Lead::factory()->create(['workspace_id' => $this->workspace->id, 'lms_milestone' => $milestone]);
        $submission = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id]);
        $submission->attribution()->create(['lead_id' => $lead->id, 'utm_campaign' => 'festive', 'utm_content' => 'priya']);
    }

    $this->actingAs($this->manager)->get(route('filament.admin.resources.creator-campaigns.view', ['record' => $this->campaign]))
        ->assertOk()
        ->assertSee(['Results', '₹30,000.00', '₹10,000.00', '₹30,000.00', '1 of 1', '10%', '₹500.00']);

    Livewire::actingAs($this->manager)->test(CreatorsRelationManager::class, ['ownerRecord' => $this->campaign, 'pageClass' => ViewCreatorCampaign::class])
        ->assertTableColumnStateSet('leads', 3, $collaboration)
        ->assertTableColumnStateSet('cpl', 10000.0, $collaboration);
});

it('moves the campaign on from its page and freezes it once closed', function () {
    $collaboration = CreatorCollaboration::factory()->create(['creator_campaign_id' => $this->campaign->id]);

    Livewire::actingAs($this->manager)
        ->test(ViewCreatorCampaign::class, ['record' => $this->campaign->getRouteKey()])
        ->callAction('status', ['status' => CreatorCampaignStatus::Completed->value])
        ->assertNotified('The campaign is now Completed');

    Livewire::actingAs($this->manager)->test(CreatorsRelationManager::class, ['ownerRecord' => $this->campaign->fresh(), 'pageClass' => ViewCreatorCampaign::class])
        ->assertActionHidden(TestAction::make('addCreator')->table())
        ->assertActionHidden(TestAction::make('changeStatus')->table($collaboration));
});

it('lets analysts see creators and campaigns but not change them', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $collaboration = CreatorCollaboration::factory()->contracted()->create(['creator_campaign_id' => $this->campaign->id]);
    $deliverable = CreatorDeliverable::factory()->published()->create(['creator_collaboration_id' => $collaboration->id]);

    Livewire::actingAs($analyst)->test(ViewCreatorCampaign::class, ['record' => $this->campaign->getRouteKey()])
        ->assertActionHidden('status')
        ->assertActionHidden('brief')
        ->assertActionHidden('edit');

    Livewire::actingAs($analyst)->test(BriefFilesRelationManager::class, ['ownerRecord' => $this->campaign, 'pageClass' => ViewCreatorCampaign::class])
        ->assertActionHidden(TestAction::make('attach')->table());

    Livewire::actingAs($analyst)->test(ProfilesRelationManager::class, ['ownerRecord' => $collaboration->creator, 'pageClass' => EditCreator::class])
        ->assertActionHidden(TestAction::make('addProfile')->table());

    Livewire::actingAs($analyst)->test(AudienceRelationManager::class, ['ownerRecord' => $collaboration->creator, 'pageClass' => EditCreator::class])
        ->assertActionHidden(TestAction::make('recordAudience')->table());

    Livewire::actingAs($analyst)->test(CreatorsRelationManager::class, ['ownerRecord' => $this->campaign, 'pageClass' => ViewCreatorCampaign::class])
        ->assertCanSeeTableRecords([$collaboration])
        ->assertActionHidden(TestAction::make('addCreator')->table())
        ->assertActionHidden(TestAction::make('recordPayment')->table($collaboration));

    Livewire::actingAs($analyst)->test(ContentRelationManager::class, ['ownerRecord' => $this->campaign, 'pageClass' => ViewCreatorCampaign::class])
        ->assertCanSeeTableRecords([$deliverable])
        ->assertActionHidden(TestAction::make('plan')->table())
        ->assertActionHidden(TestAction::make('submitDraft')->table($deliverable))
        ->assertActionHidden(TestAction::make('verifyFigures')->table($deliverable));

    $this->actingAs($analyst)->get(route('filament.admin.resources.creators.create'))->assertForbidden();
});

it('shows a member limited to some clients only their campaigns', function () {
    $other = Workspace::factory()->create();
    $theirs = CreatorCampaign::factory()->create(['workspace_id' => $other->id]);
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($member);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ListCreatorCampaigns::class)
        ->assertCanSeeTableRecords([$this->campaign])
        ->assertCanNotSeeTableRecords([$theirs]);

    Livewire::test(CreateCreatorCampaign::class)
        ->fillForm(['workspace_id' => $other->id, 'name' => 'Sneaky', 'currency' => 'INR'])
        ->call('create')
        ->assertHasFormErrors(['workspace_id']);

    $this->get(route('filament.admin.resources.creator-campaigns.view', ['record' => $theirs]))->assertNotFound();
});

it('is open to marketing staff on plans with creator campaigns, never to client users', function () {
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$this->workspace->id]);

    $this->actingAs($client)->get(route('filament.admin.resources.creator-campaigns.index'))->assertForbidden();
    $this->actingAs($client)->get(route('filament.admin.resources.creators.index'))->assertForbidden();

    $this->organization->update(['plan' => Plan::Business]);
    $this->actingAs($this->manager)->get(route('filament.admin.resources.creator-campaigns.index'))->assertOk();

    $this->organization->update(['plan' => Plan::Trial]);
    $this->actingAs($this->manager)->get(route('filament.admin.resources.creator-campaigns.index'))->assertForbidden();
    $this->actingAs($this->manager)->get(route('filament.admin.resources.creators.index'))->assertForbidden();
});
