<?php

use App\Enums\Plan;
use App\Enums\SeoAuditStatus;
use App\Enums\SeoDevice;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\SeoAudits\Pages\ViewSeoAudit;
use App\Filament\Resources\SeoAudits\RelationManagers\PagesRelationManager;
use App\Filament\Resources\SeoProjects\Pages\CreateSeoProject;
use App\Filament\Resources\SeoProjects\Pages\EditSeoProject;
use App\Filament\Resources\SeoProjects\Pages\ListSeoProjects;
use App\Filament\Resources\SeoProjects\Pages\ViewSeoProject;
use App\Filament\Resources\SeoProjects\RelationManagers\KeywordsRelationManager;
use App\Models\Membership;
use App\Models\SeoAudit;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    config(['fynnhub.seo.audit_delay_ms' => 0]);
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Home Loans']);
    $this->project = SeoProject::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme site', 'domain' => 'acme.test', 'start_url' => 'https://www.acme.test/']);
});

it('adds a client\'s website, tracked by its domain', function () {
    $other = Workspace::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(CreateSeoProject::class)
        ->fillForm(['workspace_id' => $other->id, 'name' => 'Other site', 'start_url' => 'https://WWW.Other.test/home'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(SeoProject::query()->where('workspace_id', $other->id)->sole())
        ->domain->toBe('other.test')
        ->start_url->toBe('https://WWW.Other.test/home')
        ->created_by_user_id->toBe($this->manager->id);
});

it('tracks a domain once per client', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateSeoProject::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Again', 'start_url' => 'http://acme.test'])
        ->call('create')
        ->assertHasFormErrors(['start_url']);

    $other = Workspace::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(CreateSeoProject::class)
        ->fillForm(['workspace_id' => $other->id, 'name' => 'Same site, other client', 'start_url' => 'http://acme.test'])
        ->call('create')
        ->assertHasNoFormErrors();

    $second = SeoProject::factory()->create(['workspace_id' => $this->workspace->id, 'domain' => 'second.test', 'start_url' => 'https://second.test/']);

    Livewire::actingAs($this->manager)
        ->test(EditSeoProject::class, ['record' => $second->getRouteKey()])
        ->fillForm(['start_url' => 'https://www.acme.test/'])
        ->call('save')
        ->assertHasFormErrors(['start_url']);

    expect($second->fresh()->domain)->toBe('second.test');
});

it('refuses a website on a private address', function () {
    config(['fynnhub.integrations.allow_private_hosts' => false]);

    Livewire::actingAs($this->manager)
        ->test(CreateSeoProject::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Router', 'start_url' => 'http://192.168.1.1/'])
        ->call('create')
        ->assertHasFormErrors(['start_url']);
});

it('changes the website and re-derives the domain, keeping the client', function () {
    $other = Workspace::factory()->create();

    Livewire::actingAs($this->manager)
        ->test(EditSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertFormFieldDisabled('workspace_id')
        ->fillForm(['workspace_id' => $other->id, 'start_url' => 'https://www.acme-finance.test/', 'is_active' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->project->fresh())
        ->workspace_id->toBe($this->workspace->id)
        ->domain->toBe('acme-finance.test')
        ->is_active->toBeFalse();
});

it('runs a site audit from the project and shows what it found', function () {
    Http::fake([
        'www.acme.test/robots.txt' => Http::response('', 404),
        'www.acme.test/sitemap.xml' => Http::response('', 404),
        'www.acme.test/' => Http::response('<html><head><title>Acme</title></head><body><h1>Loans</h1><a href="/rates">Rates</a></body></html>', 200, ['Content-Type' => 'text/html']),
        'www.acme.test/rates' => Http::response('', 500),
    ]);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->callAction('runAudit')
        ->assertHasNoActionErrors();

    $audit = SeoAudit::query()->sole();

    expect($audit)->status->toBe(SeoAuditStatus::Completed)->pages_checked->toBe(2)->requested_by_user_id->toBe($this->manager->id);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoAudit::class, ['record' => $audit->getRouteKey()])
        ->assertSeeInOrder(['Error: Http error — 1 page', 'Warning: Title too short — 1 page', 'Notice: Thin content — 1 page']);

    Livewire::actingAs($this->manager)
        ->test(PagesRelationManager::class, ['ownerRecord' => $audit, 'pageClass' => ViewSeoAudit::class])
        ->assertCanSeeTableRecords($audit->pages)
        ->assertSee('Returns HTTP 500.');
});

it('does not start a second audit while one is running', function () {
    SeoAudit::query()->create(['seo_project_id' => $this->project->id, 'status' => SeoAuditStatus::Running, 'max_pages' => 10]);
    Http::fake();

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->callAction('runAudit')
        ->assertNotified('Not saved');

    expect(SeoAudit::query()->count())->toBe(1);
    Http::assertNothingSent();
});

it('imports rankings from a file and removes the upload', function () {
    $file = UploadedFile::fake()->createWithContent('rankings.csv', "Keyword,Position,Date\nhome loan,4,2026-12-10\nemi,abc,2026-12-10\n");

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->callAction('importRankings', data: ['file' => $file])
        ->assertHasNoActionErrors()
        ->assertNotified('1 positions imported');

    expect(SeoKeyword::query()->sole()->keyword)->toBe('home loan')
        ->and(SeoRanking::query()->sole()->position)->toBe(4.0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('tracks keywords and shows where they rank', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
    $keyword = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'home loan']);
    SeoRanking::query()->create(['seo_keyword_id' => $keyword->id, 'date' => CarbonImmutable::parse('2026-12-01'), 'position' => 9, 'source' => 'import']);
    SeoRanking::query()->create(['seo_keyword_id' => $keyword->id, 'date' => CarbonImmutable::parse('2026-12-12'), 'position' => 4, 'url' => 'https://www.acme.test/home-loan', 'source' => 'import']);

    $keywords = fn () => Livewire::actingAs($this->manager)->test(KeywordsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => ViewSeoProject::class]);

    $keywords()
        ->assertCanSeeTableRecords([$keyword])
        ->assertTableColumnStateSet('position', 4.0, $keyword)
        ->assertTableColumnStateSet('change', 5.0, $keyword)
        ->assertSee('▲ 5')
        ->callAction(TestAction::make('create')->table(), ['keyword' => '  Home Loan EMI ', 'location' => 'Pune', 'device' => SeoDevice::Mobile->value])
        ->assertHasNoActionErrors();

    expect(SeoKeyword::query()->where('keyword', 'home loan emi')->sole())->location->toBe('Pune')->device->toBe(SeoDevice::Mobile);

    $keywords()->callAction(TestAction::make('create')->table(), ['keyword' => 'HOME LOAN', 'location' => '', 'device' => SeoDevice::Desktop->value])
        ->assertHasActionErrors(['keyword']);

    $keywords()->callAction(TestAction::make('create')->table(), ['keyword' => 'home loan', 'location' => '', 'device' => SeoDevice::Mobile->value])
        ->assertHasNoActionErrors();

    $keywords()->callAction(TestAction::make('delete')->table($keyword));

    expect(SeoKeyword::query()->whereKey($keyword->id)->exists())->toBeFalse()
        ->and(SeoRanking::query()->count())->toBe(0);
});

it('lets analysts see the work but not change it', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $keyword = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id]);

    Livewire::actingAs($analyst)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertActionHidden('runAudit')
        ->assertActionHidden('importRankings')
        ->assertActionHidden('edit');

    Livewire::actingAs($analyst)
        ->test(KeywordsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => ViewSeoProject::class])
        ->assertCanSeeTableRecords([$keyword])
        ->assertActionHidden(TestAction::make('create')->table())
        ->assertActionHidden(TestAction::make('delete')->table($keyword));

    $this->actingAs($analyst)->get(route('filament.admin.resources.seo-projects.create'))->assertForbidden();
});

it('shows a member limited to some clients only their projects and audits', function () {
    $other = Workspace::factory()->create();
    $theirs = SeoProject::factory()->create(['workspace_id' => $other->id, 'name' => 'Not yours']);
    $audit = SeoAudit::query()->create(['seo_project_id' => $theirs->id, 'status' => SeoAuditStatus::Completed, 'max_pages' => 10]);
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($member);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::test(ListSeoProjects::class)
        ->assertCanSeeTableRecords([$this->project])
        ->assertCanNotSeeTableRecords([$theirs]);

    Livewire::test(CreateSeoProject::class)
        ->fillForm(['workspace_id' => $other->id, 'name' => 'Sneaky', 'start_url' => 'https://sneaky.test/'])
        ->call('create')
        ->assertHasFormErrors(['workspace_id']);

    $this->get(route('filament.admin.resources.seo-projects.view', ['record' => $theirs]))->assertNotFound();
    $this->get(route('filament.admin.resources.seo-audits.view', ['record' => $audit]))->assertNotFound();
});

it('is closed to organizations whose plan has no SEO', function () {
    $audit = SeoAudit::query()->create(['seo_project_id' => $this->project->id, 'status' => SeoAuditStatus::Completed, 'max_pages' => 10]);
    $this->organization->update(['plan' => Plan::Trial]);
    $owner = User::factory()->role(UserRole::Owner)->create();

    $this->actingAs($owner)->get(route('filament.admin.resources.seo-projects.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('filament.admin.resources.seo-audits.view', ['record' => $audit]))->assertForbidden();
});
