<?php

use App\Enums\AssetScanStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\AssetCollections\Pages\ManageAssetCollections;
use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Models\Asset;
use App\Models\AssetCollection;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Content\Scanning\ScanResult;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    scansAs(ScanResult::clean());
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create();
});

it('uploads an asset into a collection and serves it once clean', function () {
    $collection = AssetCollection::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    Livewire::test(CreateAsset::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'file' => UploadedFile::fake()->image('festive.png', 800, 800),
            'title' => 'Festive banner',
            'tags' => ['festive', 'banner'],
            'collection_ids' => [$collection->id],
            'rights' => 'owned',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $asset = Asset::query()->sole();
    expect($asset)
        ->tags->toBe(['festive', 'banner'])
        ->current_version_id->not->toBeNull()
        ->and($asset->currentVersion)->original_name->toBe('festive.png')->scan_status->toBe(AssetScanStatus::Clean)
        ->and($asset->collections()->pluck('asset_collections.id')->all())->toBe([$collection->id]);

    Livewire::test(ViewAsset::class, ['record' => $asset->getRouteKey()])
        ->callAction('download')
        ->assertFileDownloaded('festive.png');
});

it('takes files up to the configured asset size, beyond the browser upload default', function () {
    $this->actingAs($this->manager);

    Livewire::test(CreateAsset::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id,
            'file' => UploadedFile::fake()->createWithContent('launch-film.mp4', str_repeat("\0", 13 * 1024 * 1024)),
            'title' => 'Launch film',
            'rights' => 'owned',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Asset::query()->sole()->currentVersion->original_name)->toBe('launch-film.mp4');

    Livewire::test(CreateAsset::class)
        ->fillForm(['file' => UploadedFile::fake()->create('too-long.mp4', 102_401, 'video/mp4')])
        ->call('create')
        ->assertHasFormErrors(['file']);
});

it('keeps a quarantined asset from being downloaded', function () {
    $asset = Asset::factory()->withVersion(AssetScanStatus::Pending)->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    Livewire::test(ViewAsset::class, ['record' => $asset->getRouteKey()])
        ->assertActionHidden('download');
});

it('adds a new version from the asset page', function () {
    scansAs(ScanResult::clean());
    $asset = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id]);
    $this->actingAs($this->manager);

    Livewire::test(ViewAsset::class, ['record' => $asset->getRouteKey()])
        ->callAction('newVersion', data: ['file' => UploadedFile::fake()->image('v2.png'), 'notes' => 'New colours']);

    expect($asset->fresh()->currentVersion)->number->toBe(2)->original_name->toBe('v2.png');
});

it('shows a client user only the usable assets shared with them', function () {
    $shared = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id, 'shared_with_client' => true]);
    $internal = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id]);
    $quarantined = Asset::factory()->withVersion(AssetScanStatus::Pending)->create(['workspace_id' => $this->workspace->id, 'shared_with_client' => true]);
    $otherClients = Asset::factory()->withVersion()->create(['workspace_id' => Workspace::factory()->create()->id, 'shared_with_client' => true]);
    $client = User::factory()->role(UserRole::Client, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $client->id)->sole()->workspaces()->sync([$this->workspace->id]);
    Storage::disk('local')->put($shared->currentVersion->path, 'png');
    $this->actingAs($client);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ListAssets::class)
        ->assertCanSeeTableRecords([$shared])
        ->assertCanNotSeeTableRecords([$internal, $quarantined, $otherClients])
        ->callAction(TestAction::make('download')->table($shared))
        ->assertFileDownloaded('banner.png');

    $this->get(route('filament.admin.resources.assets.view', ['record' => $internal]))->assertNotFound();
    $this->get(route('filament.admin.resources.assets.edit', ['record' => $shared]))->assertForbidden();
});

it('lets only asset managers manage collections', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    Livewire::test(ManageAssetCollections::class)->assertActionHidden('create');

    $this->actingAs($this->manager);
    Livewire::test(ManageAssetCollections::class)
        ->callAction('create', data: ['workspace_id' => $this->workspace->id, 'name' => 'Diwali 2026']);

    expect(AssetCollection::query()->sole()->name)->toBe('Diwali 2026');
});
