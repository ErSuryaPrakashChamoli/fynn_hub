<?php

use App\Enums\PageSpeedStrategy;
use App\Enums\Plan;
use App\Enums\SearchConsoleDimension;
use App\Enums\SeoAuditFrequency;
use App\Enums\SeoAuditStatus;
use App\Enums\SeoDevice;
use App\Enums\SeoSpeedCheckStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Resources\SeoAudits\Pages\ViewSeoAudit;
use App\Filament\Resources\SeoAudits\RelationManagers\PagesRelationManager;
use App\Filament\Resources\SeoProjects\Pages\CreateSeoProject;
use App\Filament\Resources\SeoProjects\Pages\EditSeoProject;
use App\Filament\Resources\SeoProjects\Pages\ListSeoProjects;
use App\Filament\Resources\SeoProjects\Pages\ViewSeoProject;
use App\Filament\Resources\SeoProjects\RelationManagers\CompetitorsRelationManager;
use App\Filament\Resources\SeoProjects\RelationManagers\KeywordsRelationManager;
use App\Jobs\ImportGoogleFigures;
use App\Models\GoogleConnection;
use App\Models\Membership;
use App\Models\SearchConsoleDay;
use App\Models\SearchConsoleRow;
use App\Models\SeoAudit;
use App\Models\SeoCompetitor;
use App\Models\SeoCompetitorRanking;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\SeoSpeedCheck;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Seo\DataForSeoRankProvider;
use App\Services\Seo\RankProvider;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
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
        ->assertActionHidden('checkSpeed')
        ->assertActionHidden('importRankings')
        ->assertActionHidden('edit');

    Livewire::actingAs($analyst)
        ->test(KeywordsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => ViewSeoProject::class])
        ->assertCanSeeTableRecords([$keyword])
        ->assertActionHidden(TestAction::make('create')->table())
        ->assertActionHidden(TestAction::make('setGroup')->table()->bulk())
        ->assertActionHidden(TestAction::make('delete')->table($keyword));

    $competitor = SeoCompetitor::factory()->create(['seo_project_id' => $this->project->id]);

    Livewire::actingAs($analyst)
        ->test(CompetitorsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => ViewSeoProject::class])
        ->assertCanSeeTableRecords([$competitor])
        ->assertActionHidden(TestAction::make('addCompetitor')->table())
        ->assertActionHidden(TestAction::make('delete')->table($competitor));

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

it('audits the site on the schedule chosen for it', function () {
    Livewire::actingAs($this->manager)
        ->test(EditSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->fillForm(['audit_frequency' => SeoAuditFrequency::Weekly->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->project->fresh()->audit_frequency)->toBe(SeoAuditFrequency::Weekly);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSee('Every week');
});

it('checks the site\'s speed and shows the figures with when Google measured them', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
    config(['fynnhub.seo.pagespeed_key' => 'test-pagespeed-key']);
    Http::fake(['www.googleapis.com/*' => fn (Request $request) => Http::response(jsonFixture('google/pagespeed_result', ['__URL__' => $request['url'], '__STRATEGY__' => $request['strategy']]))]);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSee('No speed check yet.')
        ->callAction('checkSpeed')
        ->assertHasNoActionErrors()
        ->assertNotified('Speed check started');

    expect(SeoSpeedCheck::query()->pluck('status')->unique()->all())->toBe([SeoSpeedCheckStatus::Completed])
        ->and(SeoSpeedCheck::query()->pluck('requested_by_user_id')->unique()->all())->toBe([$this->manager->id]);

    SeoSpeedCheck::factory()->create(['seo_project_id' => $this->project->id, 'strategy' => PageSpeedStrategy::Mobile, 'status' => SeoSpeedCheckStatus::Failed, 'performance_score' => null, 'error' => 'Google could not load the page: timed out.', 'checked_at' => now()]);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSeeInOrder(['Mobile', '63 / 100', '4.1 s', '0.06', '352 ms', '1.8 s', 'Needs improvement', 'this page, last 28 days', '14 Dec 2026, 15:28', 'Could not check 14 Dec 2026, 15:30: Google could not load the page: timed out.', 'Desktop', '63 / 100']);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->callAction('checkSpeed')
        ->assertHasNoActionErrors();

    expect(SeoSpeedCheck::query()->count())->toBe(5);
});

it('adds competitors, imports their positions and compares them with the site', function () {
    $keyword = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'home loan']);
    SeoRanking::query()->create(['seo_keyword_id' => $keyword->id, 'date' => CarbonImmutable::parse('2026-12-10'), 'position' => 6, 'source' => 'import']);
    $competitors = fn () => Livewire::actingAs($this->manager)->test(CompetitorsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => ViewSeoProject::class]);

    $competitors()
        ->callAction(TestAction::make('addCompetitor')->table(), ['domain' => 'https://www.Rival.test/', 'name' => 'Rival'])
        ->assertHasNoActionErrors()
        ->assertNotified('rival.test added');
    $competitors()
        ->callAction(TestAction::make('addCompetitor')->table(), ['domain' => 'rival.test'])
        ->assertNotified('Not saved');

    $rival = SeoCompetitor::query()->sole();
    $file = UploadedFile::fake()->createWithContent('rival.csv', "Keyword,Position,Date\nhome loan,3,2026-12-10\n");

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->callAction('importRankings', data: ['file' => $file, 'competitor_id' => $rival->id])
        ->assertHasNoActionErrors()
        ->assertNotified('1 positions imported');

    expect(SeoCompetitorRanking::query()->sole())->seo_competitor_id->toBe($rival->id)->position->toBe(3.0)
        ->and(SeoRanking::query()->count())->toBe(1);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSeeInOrder(['acme.test (this site)', '1 of 1', 'Rival (rival.test)', '1 of 1', '1 keywords']);

    Livewire::actingAs($this->manager)
        ->test(KeywordsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => ViewSeoProject::class])
        ->assertTableColumnStateSet('competitors', ['rival.test: 3'], $keyword);

    $competitors()
        ->assertTableColumnStateSet('keywords_count', 1, $rival)
        ->callAction(TestAction::make('delete')->table($rival));

    expect(SeoCompetitor::query()->count())->toBe(0)
        ->and(SeoCompetitorRanking::query()->count())->toBe(0);
});

it('groups keywords in bulk and filters them by group', function () {
    $loans = SeoKeyword::factory()->count(2)->sequence(['keyword' => 'home loan'], ['keyword' => 'loan rates'])->create(['seo_project_id' => $this->project->id]);
    $other = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'emi calculator', 'group' => 'Tools']);
    $keywords = fn () => Livewire::actingAs($this->manager)->test(KeywordsRelationManager::class, ['ownerRecord' => $this->project, 'pageClass' => ViewSeoProject::class]);

    $keywords()
        ->selectTableRecords($loans->modelKeys())
        ->callAction(TestAction::make('setGroup')->table()->bulk(), ['group' => ' Loans '])
        ->assertNotified('2 keywords put in "Loans"');

    expect($loans->fresh()->pluck('group')->unique()->all())->toBe(['Loans']);

    $keywords()
        ->filterTable('group', 'Loans')
        ->assertCanSeeTableRecords($loans)
        ->assertCanNotSeeTableRecords([$other]);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSeeInOrder(['Keyword groups', 'Loans', 'Tools']);

    $keywords()
        ->selectTableRecords([$other->id])
        ->callAction(TestAction::make('setGroup')->table()->bulk(), ['group' => ''])
        ->assertNotified('1 keywords taken out of their group');

    expect($other->fresh()->group)->toBeNull();
});

it('connects the project to a Search Console property the chosen Google account can use, for an admin', function () {
    Bus::fake([ImportGoogleFigures::class]);
    $connection = GoogleConnection::factory()->create(['google_email' => 'seo@agency.example']);
    GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'ga-only@agency.example']);
    Http::preventStrayRequests();
    Http::fake([
        'www.googleapis.com/webmasters/v3/sites' => Http::response(jsonFixture('google/search_console_sites')),
        'www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => []]),
    ]);

    Livewire::actingAs(User::factory()->role(UserRole::Admin)->create())
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSee('Not connected. Use Search Console → Connect Search Console')
        ->assertActionHidden('importSearchConsole')
        ->mountAction('searchConsole')
        ->assertMountedActionModalSee('seo@agency.example')
        ->assertMountedActionModalDontSee('ga-only@agency.example')
        ->fillForm(['google_connection_id' => $connection->id])
        ->assertMountedActionModalSee('The account can use: https://blog.acme-lending.example/, sc-domain:acme-lending.example.')
        ->fillForm(['search_console_site' => 'sc-domain:acme.test'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Search Console connected')
        ->assertActionVisible('importSearchConsole')
        ->assertSee('Property sc-domain:acme.test · not imported yet');

    expect($this->project->fresh())->google_connection_id->toBe($connection->id)->search_console_site->toBe('sc-domain:acme.test');
    Bus::assertDispatched(ImportGoogleFigures::class);
});

it('says why the Google account\'s Search Console properties could not be listed', function () {
    $connection = GoogleConnection::factory()->create();
    Http::preventStrayRequests();
    Http::fake(['www.googleapis.com/webmasters/v3/sites' => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'Google Search Console API has not been used in project 1234567890 before or it is disabled.'), 403)]);

    Livewire::actingAs(User::factory()->role(UserRole::Admin)->create())
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->mountAction('searchConsole')
        ->fillForm(['google_connection_id' => $connection->id])
        ->assertMountedActionModalSee('Search Console did not list the properties: Google Search Console API has not been used in project 1234567890 before or it is disabled.')
        ->assertMountedActionModalDontSee('The account is not a user of any Search Console property yet');
});

it('says why a Search Console property was not connected', function () {
    $connection = GoogleConnection::factory()->create();
    Http::preventStrayRequests();
    Http::fake(['www.googleapis.com/webmasters/v3/sites' => Http::response(['siteEntry' => []])]);

    Livewire::actingAs(User::factory()->role(UserRole::Admin)->create())
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->mountAction('searchConsole')
        ->fillForm(['google_connection_id' => $connection->id])
        ->assertMountedActionModalSee('The account is not a user of any Search Console property yet')
        ->fillForm(['search_console_site' => 'acme.test'])
        ->callMountedAction()
        ->assertNotified(Notification::make()->title('Not saved')->body('Enter the property as Search Console names it: sc-domain:example.com for a domain property, or the address with https:// and a closing slash for a URL-prefix property.')->danger());

    expect($this->project->fresh()->importsSearchConsole())->toBeFalse();
});

it('shows the last 28 days of Search Console figures with the most clicked queries and pages', function () {
    $this->project->forceFill(['google_connection_id' => GoogleConnection::factory()->create()->id, 'search_console_site' => 'sc-domain:acme.test', 'search_console_imported_at' => '2026-12-17 03:30:00', 'search_console_last_error' => 'Search Console could not answer now.'])->save();
    SearchConsoleDay::factory()->for($this->project, 'project')->create(['date' => '2026-12-14', 'clicks' => 40, 'impressions' => 1000, 'position' => 12.5]);
    SearchConsoleRow::factory()->for($this->project, 'project')->create(['date' => '2026-12-14', 'dimension' => SearchConsoleDimension::Query, 'value' => 'acme home loans', 'clicks' => 12, 'impressions' => 150]);
    SearchConsoleRow::factory()->for($this->project, 'project')->create(['date' => '2026-12-14', 'dimension' => SearchConsoleDimension::Page, 'value' => 'https://www.acme.test/home-loans/', 'clicks' => 30]);
    SearchConsoleRow::factory()->for($this->project, 'project')->create(['date' => '2026-11-01', 'dimension' => SearchConsoleDimension::Query, 'value' => 'an old query']);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSee('Property sc-domain:acme.test · last import 17 Dec 2026, 09:00')
        ->assertSee('The last import failed: Search Console could not answer now.')
        ->assertSeeInOrder(['Clicks', '40', 'Impressions', '1,000', 'Click-through rate', '4.00%', 'Average position', '12.5'])
        ->assertSee(['17 Nov 2026', '14 Dec 2026', 'acme home loans', 'https://www.acme.test/home-loans/'])
        ->assertDontSee('an old query');
});

it('imports a connected project again on request and stops importing it, but leaves choosing the Google account to those who manage integrations', function () {
    Bus::fake([ImportGoogleFigures::class]);
    $connection = GoogleConnection::factory()->create();
    $this->project->forceFill(['google_connection_id' => $connection->id, 'search_console_site' => 'sc-domain:acme.test'])->save();

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertActionHidden('searchConsole')
        ->callAction('importSearchConsole')
        ->assertNotified('Importing Search Console')
        ->callAction('disconnectSearchConsole')
        ->assertNotified('Search Console is no longer imported')
        ->assertActionHidden('importSearchConsole');

    Bus::assertDispatched(ImportGoogleFigures::class, fn (ImportGoogleFigures $job): bool => $job->kind === ImportGoogleFigures::SearchConsole && $job->id === $this->project->id && $job->days === 30);
    expect($this->project->fresh()->importsSearchConsole())->toBeFalse();

    $this->project->refresh()->forceFill(['google_connection_id' => $connection->id, 'search_console_site' => 'sc-domain:acme.test'])->save();
    expect($this->project->fresh()->importsSearchConsole())->toBeTrue();
    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertActionHidden('searchConsole')
        ->assertActionHidden('importSearchConsole')
        ->assertActionHidden('disconnectSearchConsole');
});

it('checks a project\'s keyword positions daily in the place chosen, shows why a keyword was not checked, and stops on request', function () {
    app()->bind(RankProvider::class, DataForSeoRankProvider::class);
    config(['fynnhub.seo.rank_daily_keywords' => 300]);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSee('Off: positions come from imports')
        ->assertActionHidden('stopRankChecks')
        ->mountAction('checkRankings')
        ->assertMountedActionModalSee('The rank-check provider charges each check; the organization\'s keywords are checked up to 300 a day.')
        ->fillForm(['rank_location' => 'Pune,Maharashtra,India', 'rank_language' => 'en'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Positions are checked daily')
        ->assertSee('Pune,Maharashtra,India (en)')
        ->assertActionVisible('stopRankChecks');

    expect($this->project->fresh())->rank_location->toBe('Pune,Maharashtra,India')->rank_language->toBe('en');

    $keyword = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_last_error' => "DataForSEO could not check it (40501: Invalid Field: 'location_name'.)."]);
    $waiting = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-1']);
    Livewire::actingAs($this->manager)
        ->test(KeywordsRelationManager::class, ['ownerRecord' => $this->project->fresh(), 'pageClass' => ViewSeoProject::class])
        ->assertCanSeeTableRecords([$keyword, $waiting])
        ->assertSee('Invalid Field')
        ->assertSee('Waiting for the result');

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->callAction('stopRankChecks')
        ->assertNotified('Positions are no longer checked daily')
        ->assertActionHidden('stopRankChecks');

    expect($this->project->fresh()->checksRankings())->toBeFalse();
});

it('says why daily position checks were not turned on', function () {
    app()->bind(RankProvider::class, DataForSeoRankProvider::class);

    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->callAction('checkRankings', data: ['rank_location' => 'India', 'rank_language' => 'English'])
        ->assertNotified(Notification::make()->title('Not saved')->body('Enter the language code of the searches, such as en or hi.')->danger());

    expect($this->project->fresh()->checksRankings())->toBeFalse();
});

it('offers daily position checks only where a rank-check provider is set up, to members who can change the project', function () {
    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertActionHidden('checkRankings')
        ->assertDontSee('Daily position checks');

    app()->bind(RankProvider::class, DataForSeoRankProvider::class);
    $this->project->forceFill(['rank_location' => 'India', 'rank_language' => 'en'])->save();

    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertSee('India (en)')
        ->assertActionHidden('checkRankings')
        ->assertActionHidden('stopRankChecks');

    $this->project->forceFill(['is_active' => false])->save();
    Livewire::actingAs($this->manager)
        ->test(ViewSeoProject::class, ['record' => $this->project->getRouteKey()])
        ->assertActionHidden('checkRankings')
        ->assertActionVisible('stopRankChecks');
});
