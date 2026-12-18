<?php

use App\Enums\LmsMilestone;
use App\Enums\MarketingChannelKind;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\MarketingCampaigns\Pages\CreateMarketingCampaign;
use App\Filament\Resources\MarketingCampaigns\Pages\EditMarketingCampaign;
use App\Filament\Resources\MarketingCampaigns\Pages\ListMarketingCampaigns;
use App\Filament\Resources\MarketingCampaigns\Pages\ViewMarketingCampaign;
use App\Filament\Resources\MarketingCampaigns\RelationManagers\ChannelsRelationManager;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadSubmission;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignChannel;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00', 'Asia/Kolkata'));
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Home Loans']);
    $this->account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme Meta']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-03', 'campaign_id' => '120001', 'campaign_name' => 'Home loan leads', 'adset_key' => '125001', 'adset_name' => 'Salaried', 'ad_key' => '130001', 'ad_name' => 'Ad A', 'spend' => 4000, 'impressions' => 20000, 'clicks' => 400]);
    $this->campaign = MarketingCampaign::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Diwali home loans', 'starts_on' => '2026-12-01', 'budget' => '10000', 'outcome_value_fixed' => '2000', 'outcome_value_percent' => '1']);
});

function channelsTable(User $user, MarketingCampaign $campaign): mixed
{
    return Livewire::actingAs($user)->test(ChannelsRelationManager::class, ['ownerRecord' => $campaign, 'pageClass' => ViewMarketingCampaign::class]);
}

it('creates a campaign for one of the member\'s clients, with a name unique to that client', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateMarketingCampaign::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Festive personal loans', 'starts_on' => '2026-12-10', 'currency' => 'inr', 'budget' => 50000, 'outcome_value_fixed' => 1500])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(MarketingCampaign::query()->where('name', 'Festive personal loans')->sole())
        ->currency->toBe('INR')->created_by_user_id->toBe($this->manager->id);

    Livewire::actingAs($this->manager)
        ->test(CreateMarketingCampaign::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Diwali home loans', 'starts_on' => '2026-12-10', 'currency' => 'INR'])
        ->call('create')
        ->assertHasFormErrors(['name' => 'unique']);

    Livewire::actingAs($this->manager)
        ->test(CreateMarketingCampaign::class)
        ->fillForm(['workspace_id' => Workspace::factory()->create()->id, 'name' => 'Diwali home loans', 'starts_on' => '2026-12-10', 'currency' => 'INR'])
        ->call('create')
        ->assertHasNoFormErrors();
});

it('keeps the client and currency when a campaign is edited', function () {
    Livewire::actingAs($this->manager)
        ->test(EditMarketingCampaign::class, ['record' => $this->campaign->getRouteKey()])
        ->fillForm(['name' => 'Diwali home loans 2026', 'ends_on' => '2026-12-31', 'currency' => 'USD'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->campaign->fresh())->name->toBe('Diwali home loans 2026')->ends_on->toDateString()->toBe('2026-12-31')->currency->toBe('INR');
});

it('adds an ad campaign, shows what it spent and brought, and takes it out again', function () {
    $lead = Lead::factory()->create(['workspace_id' => $this->workspace->id, 'lms_milestone' => LmsMilestone::Disbursed, 'received_at' => now()->subDays(5)]);
    LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id, 'received_at' => $lead->received_at])
        ->attribution()->create(['lead_id' => $lead->id, 'campaign_id' => '120001', 'ad_id' => '130001']);
    LeadLmsState::query()->create(['lead_id' => $lead->id, 'disbursed_amount' => 300000, 'disbursed_at' => now()]);

    channelsTable($this->manager, $this->campaign)
        ->callAction(TestAction::make('link')->table(), ['kind' => MarketingChannelKind::AdCampaign->value, 'ad' => json_encode([$this->account->id, '120001', '', '']), 'budget' => 5000])
        ->assertHasNoFormErrors()
        ->assertNotified('"Home loan leads" added');

    $channel = MarketingCampaignChannel::query()->sole();

    channelsTable($this->manager, $this->campaign)
        ->assertCanSeeTableRecords([$channel])
        ->assertTableColumnStateSet('spend', 'INR 4,000.00', $channel)
        ->assertTableColumnStateSet('outcomes', 1, $channel);

    Livewire::actingAs($this->manager)
        ->test(ViewMarketingCampaign::class, ['record' => $this->campaign->getRouteKey()])
        ->assertSee('Ad A')
        ->assertSchemaStateSet(['roas' => 1.25, 'outcomes' => 1, 'total_cost' => 4000.0]);

    channelsTable($this->manager, $this->campaign)
        ->callAction(TestAction::make('budget')->table($channel), ['budget' => 8000])
        ->assertNotified('Budget saved')
        ->callAction(TestAction::make('unlink')->table($channel))
        ->assertNotified('"Home loan leads" taken out');

    expect(MarketingCampaignChannel::query()->count())->toBe(0);
});

it('shows why a part was not added', function () {
    $this->campaign->channels()->create(['workspace_id' => $this->workspace->id, 'kind' => MarketingChannelKind::Utm, 'link_key' => 'utm:diwali', 'label' => 'diwali', 'utm_campaign' => 'diwali']);

    channelsTable($this->manager, $this->campaign)
        ->callAction(TestAction::make('link')->table(), ['kind' => MarketingChannelKind::Utm->value, 'utm_campaign' => 'Diwali'])
        ->assertNotified('Not saved');

    expect(MarketingCampaignChannel::query()->count())->toBe(1);
});

it('lets analysts see campaigns and their figures but not change them', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $channel = $this->campaign->channels()->create(['workspace_id' => $this->workspace->id, 'kind' => MarketingChannelKind::AdCampaign, 'link_key' => 'ad:x', 'label' => 'Home loan leads', 'ad_account_id' => $this->account->id, 'campaign_key' => '120001']);

    Livewire::actingAs($analyst)->test(ViewMarketingCampaign::class, ['record' => $this->campaign->getRouteKey()])
        ->assertOk()
        ->assertActionHidden('edit');

    channelsTable($analyst, $this->campaign)
        ->assertCanSeeTableRecords([$channel])
        ->assertActionHidden(TestAction::make('link')->table())
        ->assertActionHidden(TestAction::make('budget')->table($channel))
        ->assertActionHidden(TestAction::make('unlink')->table($channel));

    $this->actingAs($analyst)->get(route('filament.admin.resources.marketing-campaigns.create'))->assertForbidden();
});

it('shows a member limited to some clients only their campaigns', function () {
    $other = Workspace::factory()->create();
    $theirs = MarketingCampaign::factory()->create(['workspace_id' => $other->id]);
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($member);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ListMarketingCampaigns::class)
        ->assertCanSeeTableRecords([$this->campaign])
        ->assertCanNotSeeTableRecords([$theirs]);

    Livewire::test(CreateMarketingCampaign::class)
        ->fillForm(['workspace_id' => $other->id, 'name' => 'Sneaky', 'starts_on' => '2026-12-10', 'currency' => 'INR'])
        ->call('create')
        ->assertHasFormErrors(['workspace_id']);

    $this->get(route('filament.admin.resources.marketing-campaigns.view', ['record' => $theirs]))->assertNotFound();
});

it('is open to marketing staff on plans with paid ads, never to client users', function () {
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$this->workspace->id]);

    $this->actingAs($client)->get(route('filament.admin.resources.marketing-campaigns.index'))->assertForbidden();
    $this->actingAs($this->manager)->get(route('filament.admin.resources.marketing-campaigns.view', ['record' => $this->campaign]))->assertOk()->assertSee('Diwali home loans');

    $this->organization->update(['plan' => Plan::Trial]);
    $this->actingAs($this->manager)->get(route('filament.admin.resources.marketing-campaigns.index'))->assertForbidden();
});

it('deletes a campaign only while no distribution policy routes its leads', function () {
    $policy = DistributionPolicy::factory()->fcfs()->withConditions(['marketing_campaign_ids' => [$this->campaign->id]])->create(['name' => 'Diwali to South']);

    Livewire::actingAs($this->manager)
        ->test(EditMarketingCampaign::class, ['record' => $this->campaign->getRouteKey()])
        ->callAction(DeleteAction::class)
        ->assertNotified(Notification::make()->title('Not deleted')->body('The distribution policy "Diwali to South" routes this campaign\'s leads. Take the campaign out of the policy first.')->danger());

    expect($this->campaign->fresh())->not->toBeNull();

    $policy->update(['conditions' => []]);

    Livewire::actingAs($this->manager)
        ->test(EditMarketingCampaign::class, ['record' => $this->campaign->getRouteKey()])
        ->callAction(DeleteAction::class)
        ->assertHasNoActionErrors();

    expect($this->campaign->fresh())->toBeNull();
});
