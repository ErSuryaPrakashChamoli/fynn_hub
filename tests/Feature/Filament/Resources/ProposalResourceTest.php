<?php

use App\Enums\AgreementStatus;
use App\Enums\ChargeFrequency;
use App\Enums\OperatingMode;
use App\Enums\Plan;
use App\Enums\ProposalStatus;
use App\Enums\ProspectStage;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\Proposals\Pages\CreateProposal;
use App\Filament\Resources\Proposals\Pages\ListProposals;
use App\Filament\Resources\Proposals\Pages\ViewProposal;
use App\Filament\Resources\Prospects\Pages\ViewProspect;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ProposalNotification;
use App\Services\Clients\ProposalManager;
use App\Services\Clients\ProspectPipeline;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->organization->update(['operating_mode' => OperatingMode::Agency]);
    $this->admin = User::factory()->role(UserRole::Admin)->create();
    $this->prospect = Prospect::factory()->stage(ProspectStage::Qualified)->create(['company_name' => 'Acme Housing Finance', 'contact_name' => 'Riya Sen', 'contact_email' => 'riya@acme.test']);
    $this->service = Service::factory()->create(['name' => 'Social media management']);
    Notification::fake();
});

it('drafts a proposal for a prospect from the form, with its totals worked out', function () {
    Repeater::fake();
    $this->actingAs($this->admin);

    Livewire::withQueryParams(['prospect' => $this->prospect->id])
        ->test(CreateProposal::class)
        ->assertSchemaStateSet(['prospect_id' => $this->prospect->id, 'valid_until' => '2027-01-14'])
        ->fillForm([
            'title' => 'Growing Acme on social media',
            'currency' => 'INR',
            'lines' => [
                ['service_id' => $this->service->id, 'description' => 'Social media management', 'frequency' => ChargeFrequency::Monthly->value, 'quantity' => 1, 'unit_price' => 40000],
                ['service_id' => null, 'description' => 'Brand identity', 'frequency' => ChargeFrequency::OneTime->value, 'quantity' => 1, 'unit_price' => 25000],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Proposal::query()->sole())
        ->status->toBe(ProposalStatus::Draft)->prospect_id->toBe($this->prospect->id)->created_by_user_id->toBe($this->admin->id)
        ->monthly_total->toBe('40000.00')->one_time_total->toBe('25000.00');
});

it('asks for a catalogue service on monthly lines', function () {
    Repeater::fake();
    $this->actingAs($this->admin);

    Livewire::test(CreateProposal::class)
        ->fillForm([
            'prospect_id' => $this->prospect->id,
            'lines' => [['service_id' => null, 'description' => 'Social media management', 'frequency' => ChargeFrequency::Monthly->value, 'quantity' => 1, 'unit_price' => 40000]],
        ])
        ->call('create')
        ->assertHasFormErrors(['lines.0.service_id' => 'required']);

    expect(Proposal::query()->count())->toBe(0);
});

it('sends a draft from its page, after which it can no longer be edited', function () {
    $this->actingAs($this->admin);
    $proposal = app(ProposalManager::class)->recalculate(Proposal::factory()->withLine()->create(['prospect_id' => $this->prospect->id]));

    Livewire::test(ViewProposal::class, ['record' => $proposal->id])
        ->assertSee(['Digital marketing proposal', 'For Acme Housing Finance', '₹40,000.00'])
        ->assertActionVisible('send')
        ->mountAction('send')
        ->assertSchemaStateSet(['email' => 'riya@acme.test'])
        ->callMountedAction()
        ->assertNotified('Proposal sent to riya@acme.test')
        ->assertActionHidden('edit');

    expect($proposal->fresh()->status)->toBe(ProposalStatus::Sent);
    Notification::assertSentOnDemand(ProposalNotification::class);

    $this->get(route('filament.admin.resources.proposals.edit', ['record' => $proposal]))->assertForbidden();
});

it('records an acceptance and sets up the won client\'s agreements and invoice from the proposal\'s page', function () {
    $this->actingAs($this->admin);
    $proposal = app(ProposalManager::class)->recalculate(Proposal::factory()->withLine()->withLine(ChargeFrequency::OneTime, 25000)->create(['prospect_id' => $this->prospect->id]));
    app(ProposalManager::class)->send($proposal, 'riya@acme.test', $this->admin);

    Livewire::test(ViewProposal::class, ['record' => $proposal->id])
        ->assertActionHidden('setUp')
        ->callAction('recordAcceptance', data: ['name' => 'Riya Sen'])
        ->assertNotified('Acceptance recorded');

    app(ProspectPipeline::class)->win($this->prospect, $this->admin);

    Livewire::test(ViewProposal::class, ['record' => $proposal->id])
        ->callAction('setUp', data: ['agreements' => true, 'invoice' => true])
        ->assertNotified('1 agreement(s) drafted and a draft invoice prepared')
        ->assertActionHidden('setUp');

    expect(ServiceAgreement::query()->sole()->status)->toBe(AgreementStatus::Draft)
        ->and(Invoice::query()->sole()->subtotal)->toBe('25000.00')
        ->and($proposal->fresh())->status->toBe(ProposalStatus::Accepted)->recorded_by_user_id->toBe($this->admin->id);
});

it('offers a new proposal from an open prospect\'s page', function () {
    $this->actingAs($this->admin);

    Livewire::test(ViewProspect::class, ['record' => $this->prospect->id])
        ->assertActionVisible('newProposal')
        ->assertActionHasUrl('newProposal', route('filament.admin.resources.proposals.create', ['tenant' => $this->organization->slug, 'prospect' => $this->prospect->id]));
});

it('shows a member limited to some clients only proposals to prospects and to those clients', function () {
    $theirs = Workspace::factory()->create();
    $manager = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $manager->id)->sole()->workspaces()->sync([$theirs->id]);
    $toProspect = Proposal::factory()->create(['prospect_id' => $this->prospect->id]);
    $toTheirClient = Proposal::factory()->create(['prospect_id' => null, 'workspace_id' => $theirs->id]);
    $toAnotherClient = Proposal::factory()->create(['prospect_id' => null, 'workspace_id' => Workspace::factory()->create()->id]);
    $this->actingAs($manager);
    TenantContext::restrictToWorkspaces([$theirs->id]);

    Livewire::test(ListProposals::class)
        ->assertCanSeeTableRecords([$toProspect, $toTheirClient])
        ->assertCanNotSeeTableRecords([$toAnotherClient]);

    $this->get(route('filament.admin.resources.proposals.view', ['record' => $toAnotherClient]))->assertNotFound();
});

it('opens proposals only on plans with the agency CRM', function () {
    $this->organization->update(['plan' => Plan::Business]);

    $this->actingAs($this->admin)->get(route('filament.admin.resources.proposals.index'))->assertForbidden();
});
