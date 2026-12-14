<?php

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Enums\ImportStatus;
use App\Enums\LmsMilestone;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Pages\AdPerformance;
use App\Filament\Resources\AdAccounts\Pages\CreateAdAccount;
use App\Filament\Resources\AdAccounts\Pages\ViewAdAccount;
use App\Filament\Resources\AdSpendImports\Pages\CreateAdSpendImport;
use App\Filament\Resources\AdSpendImports\Pages\ViewAdSpendImport;
use App\Models\AdAccount;
use App\Models\AdSpendImport;
use App\Models\AdSpendSnapshot;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadSubmission;
use App\Models\MetaConnection;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Home Loans']);
});

it('sets up an ad account fed by spreadsheet imports', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'google', 'name' => 'Acme Google Ads', 'external_id' => '123-456-7890', 'currency' => 'INR', 'source' => 'import'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(AdAccount::query()->sole())
        ->platform->toBe(AdPlatform::Google)
        ->source->toBe(AdDataSource::Import)
        ->created_by_user_id->toBe($this->manager->id);
});

it('reads a Meta account\'s spend through the Marketing API only with a Meta Business token', function () {
    $connection = MetaConnection::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(CreateAdAccount::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => 'google', 'name' => 'Acme', 'currency' => 'INR'])
        ->assertFormFieldExists('source', fn ($field): bool => array_keys($field->getOptions()) === ['import'])
        ->fillForm(['platform' => 'meta', 'source' => 'meta_api', 'external_id' => 'act_99', 'meta_connection_id' => $connection->id])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(AdAccount::query()->sole())->source->toBe(AdDataSource::MetaApi)->meta_connection_id->toBe($connection->id);
});

it('imports a spend export: upload, map the columns, import', function () {
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id]);
    $file = UploadedFile::fake()->createWithContent('meta-spend.csv', "Reporting starts,Campaign name,Campaign ID,Amount spent (INR),Impressions,Link clicks\n2026-12-01,Home loan leads,120001,\"1,500.00\",20000,300\n2026-12-01,,,,,\n");

    Livewire::actingAs($this->manager)
        ->test(CreateAdSpendImport::class)
        ->fillForm(['ad_account_id' => $account->id, 'file_path' => $file])
        ->call('create')
        ->assertHasNoFormErrors();

    $import = AdSpendImport::query()->sole();

    expect($import->column_map)->toMatchArray(['date' => 'Reporting starts', 'campaign_id' => 'Campaign ID', 'spend' => 'Amount spent (INR)']);

    Livewire::actingAs($this->manager)
        ->test(ViewAdSpendImport::class, ['record' => $import->getRouteKey()])
        ->callAction('start')
        ->assertHasNoActionErrors()
        ->assertSee('No campaign ID or name');

    expect($import->fresh())->status->toBe(ImportStatus::Completed)->imported_rows->toBe(1)->failed_rows->toBe(1)
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('1500.00');
});

it('shows cost per lead by campaign and exports it with an audit record', function () {
    $this->travelTo(now()->setDate(2026, 12, 14));
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme Meta']);
    AdSpendSnapshot::factory()->create(['ad_account_id' => $account->id, 'date' => '2026-12-02', 'campaign_id' => '120001', 'campaign_name' => 'Home loan leads', 'spend' => 3000]);
    $lead = Lead::factory()->create(['workspace_id' => $this->workspace->id, 'lms_milestone' => LmsMilestone::Qualified]);
    LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id])->attribution()->create(['lead_id' => $lead->id, 'campaign_id' => '120001']);

    Livewire::actingAs($this->manager)
        ->test(AdPerformance::class)
        ->fillForm(['from' => '2026-12-01', 'until' => '2026-12-14'])
        ->assertSee('Home loan leads')
        ->assertSee('3,000.00')
        ->callAction('export')
        ->assertFileDownloaded('fynnhub-cost-per-lead-2026-12-01-2026-12-14.csv');

    expect(AuditLog::query()->where('action', 'report.exported')->sole()->properties['report'])->toBe('cost_per_lead');
});

it('lets analysts see spend but not change accounts or import', function () {
    $account = AdAccount::factory()->create(['workspace_id' => $this->workspace->id, 'source' => AdDataSource::MetaApi, 'meta_connection_id' => MetaConnection::factory()->create()->id]);
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    Http::fake();

    Livewire::actingAs($analyst)
        ->test(ViewAdAccount::class, ['record' => $account->getRouteKey()])
        ->assertActionHidden('syncSpend')
        ->assertActionHidden('importSpend')
        ->assertActionHidden('edit');

    $this->actingAs($analyst)->get(route('filament.admin.resources.ad-spend-imports.create'))->assertForbidden();
});

it('is closed to organizations whose plan has no ad spend reporting', function () {
    $this->organization->update(['plan' => Plan::Trial]);
    $owner = User::factory()->role(UserRole::Owner)->create();

    $this->actingAs($owner)->get(route('filament.admin.resources.ad-accounts.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('filament.admin.pages.cost-per-lead'))->assertForbidden();
});
