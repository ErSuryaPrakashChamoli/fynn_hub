<?php

use App\Enums\AssetScanStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\ClientPortal;
use App\Models\Brand;
use App\Models\ClientDocument;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Housing Finance']);
    $this->client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $this->client->id)->sole()->workspaces()->sync([$this->workspace->id]);
});

it('shows a client user their workspace and only the documents shared with them that passed their malware scan', function () {
    Brand::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme Home Loans']);
    $shared = ClientDocument::factory()->sharedWithClient()->create(['workspace_id' => $this->workspace->id, 'title' => 'Signed retainer']);
    $internal = ClientDocument::factory()->create(['workspace_id' => $this->workspace->id, 'title' => 'Margin sheet']);
    $otherClients = ClientDocument::factory()->sharedWithClient()->create(['workspace_id' => Workspace::factory()->create()->id]);
    $scanning = ClientDocument::factory()->sharedWithClient()->create(['workspace_id' => $this->workspace->id, 'scan_status' => AssetScanStatus::Pending]);
    $unscanned = ClientDocument::factory()->sharedWithClient()->create(['workspace_id' => $this->workspace->id, 'scan_status' => AssetScanStatus::NotScanned]);
    $this->actingAs($this->client);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ClientPortal::class)
        ->assertSee('Acme Housing Finance')
        ->assertSee('Acme Home Loans')
        ->assertCanSeeTableRecords([$shared])
        ->assertCanNotSeeTableRecords([$internal, $otherClients, $scanning, $unscanned]);

    config(['fynnhub.assets.allow_unscanned' => true]);

    Livewire::test(ClientPortal::class)->assertCanSeeTableRecords([$shared, $unscanned])->assertCanNotSeeTableRecords([$scanning]);
});

it('lets a client user download a document shared with them', function () {
    Storage::fake('local');
    $document = ClientDocument::factory()->sharedWithClient()->create(['workspace_id' => $this->workspace->id, 'file_name' => 'retainer.pdf']);
    Storage::disk('local')->put($document->path, '%PDF-1.4');
    $this->actingAs($this->client);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ClientPortal::class)
        ->callAction(TestAction::make('download')->table($document))
        ->assertFileDownloaded('retainer.pdf');
});

it('is the client users\' home, not the agency team\'s', function () {
    $this->actingAs($this->client)->get(route('filament.admin.pages.portal'))->assertOk()->assertSee('Acme Housing Finance');

    $this->actingAs(User::factory()->role(UserRole::Owner)->create())->get(route('filament.admin.pages.portal'))->assertForbidden();
});
