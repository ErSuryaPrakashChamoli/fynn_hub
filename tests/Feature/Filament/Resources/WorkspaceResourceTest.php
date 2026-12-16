<?php

use App\Enums\AssetScanStatus;
use App\Enums\OperatingMode;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Resources\AdAccounts\Pages\ListAdAccounts;
use App\Filament\Resources\ContentItems\Pages\ListContentItems;
use App\Filament\Resources\SeoProjects\Pages\ListSeoProjects;
use App\Filament\Resources\SocialAccounts\Pages\ListSocialAccounts;
use App\Filament\Resources\Workspaces\Pages\ManageWorkspaces;
use App\Filament\Resources\Workspaces\Pages\ViewWorkspace;
use App\Filament\Resources\Workspaces\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Workspaces\WorkspaceResource;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\ClientAccount;
use App\Models\ClientActivity;
use App\Models\ClientContact;
use App\Models\ClientDocument;
use App\Models\ClientRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientOnboarding;
use App\Services\Content\Scanning\ScanResult;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
});

it('adds a workspace with a unique slug in the current organization', function () {
    Workspace::factory()->create(['name' => 'Acme Loans', 'slug' => 'acme-loans']);

    Livewire::test(ManageWorkspaces::class)
        ->callAction('create', data: ['name' => 'Acme Loans', 'industry' => 'Lending'])
        ->assertHasNoFormErrors();

    expect(Workspace::query()->where('name', 'Acme Loans')->pluck('slug')->sort()->values()->all())->toBe(['acme-loans', 'acme-loans-2'])
        ->and(Workspace::query()->latest('id')->first()->organization_id)->toBe($this->organization->id);
});

it('stops at the plan\'s workspace limit', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    Livewire::test(ManageWorkspaces::class)
        ->callAction('create', data: ['name' => 'Second brand'])
        ->assertNotified('Not saved');

    expect(Workspace::query()->count())->toBe(1);
});

it('archives a workspace but never the default one', function () {
    $workspace = Workspace::factory()->create();
    $default = Workspace::query()->where('is_default', true)->sole();

    Livewire::test(ManageWorkspaces::class)
        ->assertActionHidden(TestAction::make('archive')->table($default))
        ->callAction(TestAction::make('archive')->table($workspace));

    expect($workspace->fresh()->status)->toBe('archived')
        ->and($default->fresh()->status)->toBe('active');
});

it('shows a client\'s profile to the agency team and lets only managers change it', function () {
    $workspace = Workspace::factory()->create(['legal_name' => 'Acme Housing Finance Ltd']);
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    $this->get(route('filament.admin.resources.workspaces.view', ['record' => $workspace]))
        ->assertOk()
        ->assertSee('Acme Housing Finance Ltd');
    $this->get(route('filament.admin.resources.workspaces.edit', ['record' => $workspace]))->assertForbidden();

    $this->actingAs(User::factory()->role(UserRole::AccountManager)->create());
    $this->get(route('filament.admin.resources.workspaces.edit', ['record' => $workspace]))->assertOk();
});

it('lets account managers edit a client but not archive it', function () {
    $workspace = Workspace::factory()->create();
    $this->actingAs(User::factory()->role(UserRole::AccountManager)->create());

    Livewire::test(ManageWorkspaces::class)
        ->assertActionHidden(TestAction::make('archive')->table($workspace))
        ->assertActionVisible(TestAction::make('edit')->table($workspace));
});

it('keeps client documents on private storage and serves them only through an audited download', function () {
    Storage::fake('local');
    scansAs(ScanResult::clean());
    $workspace = Workspace::factory()->create();
    $this->actingAs(User::factory()->role(UserRole::AccountManager)->create());

    $component = Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $workspace, 'pageClass' => ViewWorkspace::class])
        ->callAction(TestAction::make('create')->table(), data: [
            'path' => UploadedFile::fake()->createWithContent('proposal.pdf', '%PDF-1.4 proposal'),
            'type' => 'proposal',
            'title' => 'Q1 proposal',
            'status' => 'sent',
        ])
        ->assertHasNoFormErrors();

    $document = ClientDocument::query()->sole();

    expect($document)
        ->workspace_id->toBe($workspace->id)
        ->file_name->toBe('proposal.pdf')
        ->sha256->toBe(hash('sha256', '%PDF-1.4 proposal'))
        ->shared_with_client->toBeFalse()
        ->and($document->path)->toStartWith('client-documents/'.$this->organization->id.'/');
    Storage::disk('local')->assertExists($document->path);

    $component->callAction(TestAction::make('download')->table($document))->assertFileDownloaded('proposal.pdf');
    expect(AuditLog::query()->where('action', 'client_document.downloaded')->count())->toBe(1);

    $component->callAction(TestAction::make('delete')->table($document));
    Storage::disk('local')->assertMissing($document->path);
    expect(ClientDocument::query()->count())->toBe(0);
});

it('serves a client document only once its malware scan passes', function () {
    Storage::fake('local');
    $workspace = Workspace::factory()->create();
    $scanning = ClientDocument::factory()->create(['workspace_id' => $workspace->id, 'file_name' => 'proposal.pdf', 'scan_status' => AssetScanStatus::Pending]);
    $infected = ClientDocument::factory()->create(['workspace_id' => $workspace->id, 'scan_status' => AssetScanStatus::Infected]);
    Storage::disk('local')->put($scanning->path, '%PDF-1.4 proposal');
    $this->actingAs(User::factory()->role(UserRole::AccountManager)->create());

    $component = Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $workspace, 'pageClass' => ViewWorkspace::class])
        ->assertActionVisible(TestAction::make('download')->table($scanning))
        ->assertActionHidden(TestAction::make('download')->table($infected))
        ->callAction(TestAction::make('download')->table($scanning))
        ->assertNotified('Not available')
        ->assertNoFileDownloaded();

    $scanning->forceFill(['scan_status' => AssetScanStatus::Clean])->save();

    $component->callAction(TestAction::make('download')->table($scanning))->assertFileDownloaded('proposal.pdf');
    expect(AuditLog::query()->where('action', 'client_document.downloaded')->count())->toBe(1);
});

it('renders every tab of a client with data in it', function () {
    $this->actingAs(User::factory()->role(UserRole::AccountManager)->create());
    $workspace = Workspace::factory()->create();
    $brand = Brand::factory()->create(['workspace_id' => $workspace->id]);
    ClientContact::factory()->create(['workspace_id' => $workspace->id, 'name' => 'Riya Sen']);
    ClientAccount::factory()->create(['workspace_id' => $workspace->id, 'brand_id' => $brand->id, 'handle' => 'acmeloans']);
    ClientDocument::factory()->create(['workspace_id' => $workspace->id, 'brand_id' => $brand->id, 'expires_on' => today()->addDays(5)]);
    ClientRequest::factory()->create(['workspace_id' => $workspace->id]);
    ClientActivity::factory()->create(['workspace_id' => $workspace->id, 'follow_up_on' => today()]);
    app(ClientOnboarding::class)->start($workspace);

    $this->get(route('filament.admin.resources.workspaces.view', ['record' => $workspace]))->assertOk();

    foreach (WorkspaceResource::getRelations() as $relationManager) {
        Livewire::test($relationManager, ['ownerRecord' => $workspace, 'pageClass' => ViewWorkspace::class])
            ->assertSuccessful()
            ->assertCountTableRecords($workspace->{(new ReflectionProperty($relationManager, 'relationship'))->getValue()}()->count());
    }
});

it('names a workspace after the operating mode in content, social, ads and SEO', function (string $page) {
    Livewire::test($page)->assertTableColumnExists('workspace.name', fn (TextColumn $column): bool => $column->getLabel() === 'Brand');

    $this->organization->update(['operating_mode' => OperatingMode::Agency]);

    Livewire::test($page)->assertTableColumnExists('workspace.name', fn (TextColumn $column): bool => $column->getLabel() === 'Client');
})->with([
    'content' => ListContentItems::class,
    'social accounts' => ListSocialAccounts::class,
    'ad accounts' => ListAdAccounts::class,
    'SEO projects' => ListSeoProjects::class,
]);
