<?php

use App\Enums\OperatingMode;
use App\Enums\Plan;
use App\Enums\ProspectStage;
use App\Enums\UserRole;
use App\Filament\Resources\Prospects\Pages\CreateProspect;
use App\Filament\Resources\Prospects\Pages\ListProspects;
use App\Filament\Resources\Prospects\Pages\ViewProspect;
use App\Filament\Resources\Workspaces\RelationManagers\ActivitiesRelationManager;
use App\Filament\Resources\Workspaces\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Workspaces\WorkspaceResource;
use App\Models\ClientActivity;
use App\Models\ClientDocument;
use App\Models\Prospect;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->organization->update(['operating_mode' => OperatingMode::Agency]);
    $this->seller = User::factory()->role(UserRole::AccountManager)->create();
    $this->actingAs($this->seller);
});

it('lists the open pipeline by default', function () {
    $open = Prospect::factory()->stage(ProspectStage::Qualified)->create();
    $lost = Prospect::factory()->stage(ProspectStage::Lost)->create();

    Livewire::test(ListProspects::class)
        ->assertCanSeeTableRecords([$open])
        ->assertCanNotSeeTableRecords([$lost]);
});

it('adds a prospect at the start of the pipeline, owned by whoever adds it, with contact details encrypted', function () {
    Livewire::test(CreateProspect::class)
        ->fillForm([
            'company_name' => 'Acme Housing Finance',
            'source' => 'referral',
            'contact_name' => 'Riya Sen',
            'contact_email' => 'riya@acme.test',
            'estimated_monthly_value' => 75000,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $prospect = Prospect::query()->sole();

    expect($prospect)
        ->stage->toBe(ProspectStage::New)
        ->owner_user_id->toBe($this->seller->id)
        ->contact_email->toBe('riya@acme.test')
        ->and(DB::table('prospects')->value('contact_email'))->not->toContain('riya@acme.test');
});

it('signs a prospect as a client and opens the new client', function () {
    $prospect = Prospect::factory()->stage(ProspectStage::Negotiation)->create(['company_name' => 'Acme Housing Finance']);

    Livewire::test(ViewProspect::class, ['record' => $prospect->getRouteKey()])
        ->callAction('win', data: ['name' => 'Acme HFC', 'account_manager_user_id' => $this->seller->id])
        ->assertHasNoActionErrors()
        ->assertRedirect(WorkspaceResource::getUrl('view', ['record' => Workspace::query()->where('name', 'Acme HFC')->sole()]));

    expect($prospect->fresh()->stage)->toBe(ProspectStage::Won);
});

it('records a lost prospect with its reason and hides the edit action', function () {
    $prospect = Prospect::factory()->create();

    Livewire::test(ViewProspect::class, ['record' => $prospect->getRouteKey()])
        ->callAction('lose', data: ['reason' => 'no_budget'])
        ->assertActionHidden('edit')
        ->assertActionVisible('reopen');

    expect($prospect->fresh()->stage)->toBe(ProspectStage::Lost);
});

it('is only for agencies whose plan includes the agency CRM, and only for people who sell', function () {
    $url = route('filament.admin.resources.prospects.index');

    $this->get($url)->assertOk();

    $this->organization->update(['plan' => Plan::Business]);
    $this->get($url)->assertForbidden();

    $this->organization->update(['plan' => Plan::Agency, 'operating_mode' => OperatingMode::Business]);
    $this->get($url)->assertForbidden();

    $this->organization->update(['operating_mode' => OperatingMode::Agency]);
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create())->get($url)->assertForbidden();
});

it('renders a prospect with its communications and documents', function () {
    $prospect = Prospect::factory()->create();
    ClientActivity::factory()->create(['prospect_id' => $prospect->id, 'subject' => 'Intro call']);
    ClientDocument::factory()->create(['workspace_id' => null, 'prospect_id' => $prospect->id, 'title' => 'Pitch deck']);

    $this->get(route('filament.admin.resources.prospects.view', ['record' => $prospect]))->assertOk();

    Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $prospect, 'pageClass' => ViewProspect::class])->assertSee('Intro call');
    Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $prospect, 'pageClass' => ViewProspect::class])->assertSee('Pitch deck');
});
