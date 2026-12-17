<?php

use App\Enums\ExperimentStatus;
use App\Enums\Plan;
use App\Enums\SnippetInstallStatus;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\WebsiteAnalytics;
use App\Filament\Resources\UtmLinks\Pages\CreateUtmLink;
use App\Filament\Resources\UtmLinks\Pages\ListUtmLinks;
use App\Filament\Resources\Websites\Pages\CreateWebsite;
use App\Filament\Resources\Websites\Pages\EditWebsite;
use App\Filament\Resources\Websites\Pages\ViewWebsite;
use App\Filament\Resources\Websites\RelationManagers\ExperimentsRelationManager;
use App\Filament\Resources\Websites\RelationManagers\FunnelsRelationManager;
use App\Jobs\ImportGoogleFigures;
use App\Models\GoogleAnalyticsDay;
use App\Models\GoogleConnection;
use App\Models\Membership;
use App\Models\User;
use App\Models\UtmLink;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Models\WebsiteExperiment;
use App\Models\WebsiteExperimentExposure;
use App\Models\WebsiteFunnel;
use App\Models\Workspace;
use App\Services\Website\WebsiteSnippet;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-15 06:30:00');
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Acme Home Loans']);
    $this->website = Website::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Acme site', 'domain' => 'acme.test']);
});

it('adds a website with its own site key, measured on its domain', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateWebsite::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Loans site', 'domain' => 'https://WWW.Loans.test/home', 'allowed_origins' => ['http://localhost:3000']])
        ->call('create')
        ->assertHasNoFormErrors();

    $website = Website::query()->where('domain', 'loans.test')->sole();

    expect($website)
        ->site_key->toMatch('/^site_[A-Za-z0-9]{24}$/')
        ->allowed_origins->toBe(['http://localhost:3000'])
        ->created_by_user_id->toBe($this->manager->id)
        ->and($website->allowsOrigin('https://shop.loans.test'))->toBeTrue();
});

it('refuses a website it cannot measure', function (array $data, string $field) {
    Livewire::actingAs($this->manager)
        ->test(CreateWebsite::class)
        ->fillForm(['workspace_id' => $this->workspace->id, 'name' => 'Site', ...$data])
        ->call('create')
        ->assertHasFormErrors([$field]);
})->with([
    'already measured for the client' => [['domain' => 'www.acme.test'], 'domain'],
    'not a domain' => [['domain' => 'my website'], 'domain'],
    'an IP address' => [['domain' => '10.0.0.1'], 'domain'],
    'an origin with a path' => [['domain' => 'new.test', 'allowed_origins' => ['https://staging.test/app']], 'allowed_origins.0'],
]);

it('changes a website but not its client or key', function () {
    $key = $this->website->site_key;

    Livewire::actingAs($this->manager)
        ->test(EditWebsite::class, ['record' => $this->website->getRouteKey()])
        ->assertFormFieldDisabled('workspace_id')
        ->fillForm(['domain' => 'acme-finance.test', 'is_active' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->website->fresh())->domain->toBe('acme-finance.test')->is_active->toBeFalse()->site_key->toBe($key)->workspace_id->toBe($this->workspace->id);
});

it('checks a page of the website for its tag and shows the result', function () {
    Http::fake(['https://acme.test/loans' => Http::response('<html><head>'.app(WebsiteSnippet::class)->tag($this->website).'</head></html>', 200, ['Content-Type' => 'text/html'])]);

    Livewire::actingAs($this->manager)
        ->test(ViewWebsite::class, ['record' => $this->website->getRouteKey()])
        ->callAction('checkInstall', ['path' => 'loans'])
        ->assertNotified('Snippet: Installed')
        ->assertSee(['Installed', 'https://acme.test/loans']);

    expect($this->website->fresh()->install_status)->toBe(SnippetInstallStatus::Installed);

    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ViewWebsite::class, ['record' => $this->website->getRouteKey()])
        ->assertActionHidden('checkInstall');
});

it('shows the install tag and replaces the site key on request', function () {
    $old = $this->website->site_key;

    Livewire::actingAs($this->manager)
        ->test(ViewWebsite::class, ['record' => $this->website->getRouteKey()])
        ->assertSee(route('api.v1.collect.script', ['siteKey' => $old]))
        ->assertSee('data-fli-cta')
        ->callAction('rotateKey')
        ->assertNotified('New site key created');

    expect($this->website->fresh()->site_key)->not->toBe($old)->toMatch('/^site_[A-Za-z0-9]{24}$/');
});

it('defines funnels of two to ten steps', function () {
    $funnels = fn () => Livewire::actingAs($this->manager)->test(FunnelsRelationManager::class, ['ownerRecord' => $this->website, 'pageClass' => ViewWebsite::class]);
    $undo = Repeater::fake();

    $funnels()->callAction(TestAction::make('create')->table(), ['name' => 'Apply', 'steps' => [
        ['label' => 'Loan page', 'event' => 'page_view', 'value' => '/loans/*'],
        ['label' => '', 'event' => 'form_submit', 'value' => 'apply'],
    ]])->assertHasNoActionErrors();

    $funnels()->callAction(TestAction::make('create')->table(), ['name' => 'Too short', 'steps' => [['label' => '', 'event' => 'page_view', 'value' => '']]])
        ->assertHasActionErrors(['steps']);

    $undo();

    expect(WebsiteFunnel::query()->sole()->steps)->toBe([
        ['label' => 'Loan page', 'event' => 'page_view', 'value' => '/loans/*'],
        ['label' => null, 'event' => 'form_submit', 'value' => 'apply'],
    ]);
});

it('runs an experiment from draft to results', function () {
    $experiments = fn () => Livewire::actingAs($this->manager)->test(ExperimentsRelationManager::class, ['ownerRecord' => $this->website, 'pageClass' => ViewWebsite::class]);
    $undo = Repeater::fake();

    $experiments()->callAction(TestAction::make('create')->table(), [
        'name' => 'Hero headline', 'key' => 'hero', 'goal_event' => 'form_submit', 'goal_value' => 'apply',
        'variants' => [['key' => 'a', 'label' => 'Control', 'weight' => 50], ['key' => 'b', 'label' => 'Shorter', 'weight' => 40]],
    ])->assertNotified('Not saved');

    $experiments()->callAction(TestAction::make('create')->table(), [
        'name' => 'Hero headline', 'key' => 'hero', 'goal_event' => 'form_submit', 'goal_value' => 'apply',
        'variants' => [['key' => 'a', 'label' => 'Control', 'weight' => 50], ['key' => 'b', 'label' => 'Shorter', 'weight' => 50]],
    ])->assertHasNoActionErrors();

    $undo();
    $experiment = WebsiteExperiment::query()->sole();

    expect($experiment)->variants->toBe([['key' => 'a', 'label' => 'Control', 'weight' => 50], ['key' => 'b', 'label' => 'Shorter', 'weight' => 50]])
        ->created_by_user_id->toBe($this->manager->id);

    $experiments()
        ->assertActionHidden(TestAction::make('results')->table($experiment))
        ->callAction(TestAction::make('start')->table($experiment));

    expect($experiment->fresh()->status)->toBe(ExperimentStatus::Running);

    WebsiteExperimentExposure::query()->create(['website_experiment_id' => $experiment->id, 'visitor_id' => 'visitor-1', 'variant_key' => 'b', 'first_seen_at' => now()]);

    $experiments()
        ->assertActionHidden(TestAction::make('edit')->table($experiment))
        ->assertActionHidden(TestAction::make('delete')->table($experiment))
        ->assertActionVisible(TestAction::make('results')->table($experiment));

    Livewire::actingAs($this->manager)
        ->withQueryParams(['website' => $this->website->id])
        ->test(WebsiteAnalytics::class)
        ->assertSee('Experiment: Hero headline')
        ->assertSee('Needs at least 100 visitors per variant');

    $experiments()->callAction(TestAction::make('stop')->table($experiment));

    expect($experiment->fresh()->status)->toBe(ExperimentStatus::Stopped);
});

it('refuses an experiment key already used on the website', function () {
    WebsiteExperiment::factory()->create(['website_id' => $this->website->id, 'key' => 'hero']);
    $undo = Repeater::fake();

    Livewire::actingAs($this->manager)
        ->test(ExperimentsRelationManager::class, ['ownerRecord' => $this->website, 'pageClass' => ViewWebsite::class])
        ->callAction(TestAction::make('create')->table(), [
            'name' => 'Again', 'key' => 'hero', 'goal_event' => 'cta_click',
            'variants' => [['key' => 'a', 'label' => 'Control', 'weight' => 50], ['key' => 'b', 'label' => 'B', 'weight' => 50]],
        ])
        ->assertHasActionErrors(['key']);

    $undo();
});

it('reports what visitors did on the chosen website in the organization\'s days', function () {
    $other = Website::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Other site']);
    $event = fn (string $type, string $at, array $fields = []) => WebsiteEvent::query()->create([
        'website_id' => $this->website->id, 'occurred_at' => $at, 'event' => $type, 'visitor_id' => 'visitor-1', 'session_id' => 'session-1', 'path' => '/loans', 'device' => 'mobile', ...$fields,
    ]);
    $event('page_view', '2026-12-14 19:00:00', ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'diwali-loans']);
    $event('cta_click', '2026-12-14 19:01:00', ['label' => 'Apply now']);
    $event('form_start', '2026-12-14 19:02:00', ['form_key' => 'apply']);
    $event('form_abandon', '2026-12-14 19:03:00', ['form_key' => 'apply', 'label' => 'pan']);
    $event('page_view', '2026-12-14 18:00:00', ['path' => '/yesterday-in-india']);
    WebsiteFunnel::query()->create(['website_id' => $this->website->id, 'name' => 'Apply journey', 'steps' => [['event' => 'page_view', 'value' => '/loans'], ['event' => 'cta_click', 'value' => 'Apply now']]]);

    Livewire::actingAs($this->manager)
        ->withQueryParams(['website' => $this->website->id])
        ->test(WebsiteAnalytics::class)
        ->assertSet('filters.website_id', $this->website->id)
        ->fillForm(['from' => '2026-12-15', 'until' => '2026-12-15'])
        ->assertSee('diwali-loans')
        ->assertSee('Apply now')
        ->assertSee('pan (1)')
        ->assertSee('Funnel: Apply journey')
        ->assertSee('Mobile: 1')
        ->assertSee(['Conversion rate', '0.0%'])
        ->assertDontSee('/yesterday-in-india')
        ->fillForm(['website_id' => $other->id])
        ->assertSee('No visits in');
});

it('builds campaign links with consistent tags', function () {
    Livewire::actingAs($this->manager)
        ->test(CreateUtmLink::class)
        ->fillForm([
            'workspace_id' => $this->workspace->id, 'name' => 'Diwali offer', 'base_url' => 'https://www.acme.test/loans?ref=1&utm_source=old#apply',
            'utm_source' => ' Facebook ', 'utm_medium' => 'Paid-Social', 'utm_campaign' => 'Diwali Loans', 'utm_content' => '', 'utm_term' => '',
        ])
        ->assertSee('https://www.acme.test/loans?ref=1&utm_source=facebook&utm_medium=paid-social&utm_campaign=Diwali%20Loans#apply')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(UtmLink::query()->sole())
        ->utm_source->toBe('facebook')
        ->utm_medium->toBe('paid-social')
        ->utm_campaign->toBe('Diwali Loans')
        ->utm_content->toBeNull()
        ->url->toBe('https://www.acme.test/loans?ref=1&utm_source=facebook&utm_medium=paid-social&utm_campaign=Diwali%20Loans#apply')
        ->created_by_user_id->toBe($this->manager->id);

    Livewire::actingAs($this->manager)->test(ListUtmLinks::class)->assertSee('Diwali offer');
});

it('lets analysts see websites and reports but not change them', function () {
    $analyst = User::factory()->role(UserRole::Analyst)->create();
    $experiment = WebsiteExperiment::factory()->create(['website_id' => $this->website->id]);

    Livewire::actingAs($analyst)
        ->test(ViewWebsite::class, ['record' => $this->website->getRouteKey()])
        ->assertActionHidden('rotateKey')
        ->assertActionHidden('edit')
        ->assertActionVisible('analytics');

    Livewire::actingAs($analyst)
        ->test(ExperimentsRelationManager::class, ['ownerRecord' => $this->website, 'pageClass' => ViewWebsite::class])
        ->assertActionHidden(TestAction::make('create')->table())
        ->assertActionHidden(TestAction::make('start')->table($experiment));

    $this->actingAs($analyst)->get(route('filament.admin.resources.websites.create'))->assertForbidden();
    $this->actingAs($analyst)->get(route('filament.admin.resources.utm-links.create'))->assertForbidden();
    $this->actingAs($analyst)->get(route('filament.admin.pages.website-analytics'))->assertOk();
});

it('shows a member limited to some clients only their websites', function () {
    $other = Workspace::factory()->create();
    $theirs = Website::factory()->create(['workspace_id' => $other->id, 'name' => 'Not yours']);
    $member = User::factory()->role(UserRole::AccountManager, $this->organization, WorkspaceAccess::Selected)->create();
    Membership::query()->where('user_id', $member->id)->sole()->workspaces()->sync([$this->workspace->id]);
    $this->actingAs($member);
    TenantContext::restrictToWorkspaces([$this->workspace->id]);

    Livewire::withQueryParams(['website' => $theirs->id])
        ->test(WebsiteAnalytics::class)
        ->assertSet('filters.website_id', $this->website->id)
        ->fillForm(['website_id' => $theirs->id])
        ->assertDontSee('Not yours');

    $this->get(route('filament.admin.resources.websites.view', ['record' => $theirs]))->assertNotFound();
});

it('is closed to organizations whose plan has no website analytics', function () {
    $this->organization->update(['plan' => Plan::Trial]);
    $owner = User::factory()->role(UserRole::Owner)->create();

    $this->actingAs($owner)->get(route('filament.admin.resources.websites.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('filament.admin.pages.website-analytics'))->assertForbidden();
    $this->actingAs($owner)->get(route('filament.admin.resources.utm-links.index'))->assertForbidden();
});

it('deletes website events past the retention period', function () {
    config(['fynnhub.retention.website_event_days' => 30]);
    $event = fn (string $at) => WebsiteEvent::query()->create(['website_id' => $this->website->id, 'occurred_at' => $at, 'event' => 'page_view', 'visitor_id' => 'visitor-1', 'session_id' => 'session-1', 'path' => '/', 'device' => 'desktop']);
    $old = $event('2026-11-15 06:29:59');
    $kept = $event('2026-11-15 06:30:01');

    $this->artisan('fynnhub:prune')->assertSuccessful();

    expect(WebsiteEvent::query()->pluck('id')->all())->toBe([$kept->id])
        ->and($old->id)->not->toBe($kept->id);
});

it('connects the website to a GA4 property the chosen Google account can see, for an admin', function () {
    Bus::fake([ImportGoogleFigures::class]);
    $connection = GoogleConnection::factory()->create(['google_email' => 'reports@agency.example']);
    GoogleConnection::factory()->onlyFor(GoogleConnection::DataManagerScope)->create(['google_email' => 'ads-only@agency.example']);
    Http::preventStrayRequests();
    Http::fake([
        'analyticsadmin.googleapis.com/*' => Http::response(jsonFixture('google/ga4_account_summaries')),
        'analyticsdata.googleapis.com/*' => Http::response(['rows' => [], 'rowCount' => 0]),
    ]);

    Livewire::actingAs(User::factory()->role(UserRole::Admin)->create())
        ->test(ViewWebsite::class, ['record' => $this->website->getRouteKey()])
        ->assertActionHidden('importGoogleAnalytics')
        ->assertSee('Not connected: use "Connect Google Analytics"')
        ->mountAction('googleAnalytics')
        ->assertMountedActionModalSee('reports@agency.example')
        ->assertMountedActionModalDontSee('ads-only@agency.example')
        ->fillForm(['google_connection_id' => $connection->id])
        ->assertMountedActionModalSee('The account can see: Acme – GA4 (345678901) · Acme Lending; Acme blog (345678902) · Acme Lending; Bright Homes site (456789012) · Bright Homes.')
        ->fillForm(['ga4_property_id' => '345678901'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Google Analytics connected')
        ->assertActionVisible('importGoogleAnalytics')
        ->assertSee(['Acme – GA4 (345678901)', 'reports@agency.example']);

    expect($this->website->fresh())->google_connection_id->toBe($connection->id)->ga4_property_id->toBe('345678901');
    Bus::assertDispatched(ImportGoogleFigures::class);
});

it('says why a GA4 property was not connected', function () {
    Bus::fake([ImportGoogleFigures::class]);
    $connection = GoogleConnection::factory()->create(['google_email' => 'reports@agency.example']);
    Http::preventStrayRequests();
    Http::fake([
        'analyticsadmin.googleapis.com/*' => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'Google Analytics Admin API is disabled.'), 403),
        'analyticsdata.googleapis.com/*' => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'No access to this property.'), 403),
    ]);

    Livewire::actingAs(User::factory()->role(UserRole::Admin)->create())
        ->test(ViewWebsite::class, ['record' => $this->website->getRouteKey()])
        ->mountAction('googleAnalytics')
        ->fillForm(['google_connection_id' => $connection->id])
        ->assertMountedActionModalSee('Google Analytics did not list the properties: Google Analytics Admin API is disabled.')
        ->fillForm(['ga4_property_id' => '345678901'])
        ->callMountedAction()
        ->assertNotified(Notification::make()->title('Not saved')->body('The Google account reports@agency.example cannot read GA4 property 345678901 (No access to this property.). Give it at least Viewer access in Google Analytics → Admin → Property access management.')->danger());

    expect($this->website->fresh()->importsGoogleAnalytics())->toBeFalse();
    Bus::assertNotDispatched(ImportGoogleFigures::class);
});

it('imports a connected website again on request and stops importing it, but leaves choosing the Google account to those who manage integrations', function () {
    Bus::fake([ImportGoogleFigures::class]);
    $connection = GoogleConnection::factory()->create();
    $this->website->forceFill(['google_connection_id' => $connection->id, 'ga4_property_id' => '345678901', 'ga4_last_error' => 'Google Analytics could not answer now.'])->save();

    Livewire::actingAs($this->manager)
        ->test(ViewWebsite::class, ['record' => $this->website->getRouteKey()])
        ->assertActionHidden('googleAnalytics')
        ->assertSee('Google Analytics could not answer now.')
        ->callAction('importGoogleAnalytics')
        ->assertNotified('Importing Google Analytics')
        ->callAction('disconnectGoogleAnalytics')
        ->assertNotified('Google Analytics is no longer imported')
        ->assertActionHidden('importGoogleAnalytics')
        ->assertActionHidden('disconnectGoogleAnalytics');

    Bus::assertDispatched(ImportGoogleFigures::class, fn (ImportGoogleFigures $job): bool => $job->kind === ImportGoogleFigures::Analytics && $job->id === $this->website->id && $job->days === 30);
    expect($this->website->fresh()->importsGoogleAnalytics())->toBeFalse();

    $this->website->refresh()->forceFill(['google_connection_id' => $connection->id, 'ga4_property_id' => '345678901'])->save();
    expect($this->website->fresh()->importsGoogleAnalytics())->toBeTrue();
    Livewire::actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->test(ViewWebsite::class, ['record' => $this->website->getRouteKey()])
        ->assertActionHidden('googleAnalytics')
        ->assertActionHidden('importGoogleAnalytics')
        ->assertActionHidden('disconnectGoogleAnalytics');
});

it('shows the figures imported from Google Analytics for the chosen days', function () {
    $this->website->forceFill(['google_connection_id' => GoogleConnection::factory()->create()->id, 'ga4_property_id' => '345678901', 'ga4_property_name' => 'Acme – GA4', 'ga4_imported_at' => '2026-12-15 01:00:00', 'ga4_last_error' => 'Google Analytics could not answer now (503: The service is currently unavailable.). It is tried again on the next import.'])->save();
    GoogleAnalyticsDay::factory()->for($this->website)->create(['date' => '2026-12-14', 'channel_group' => 'Organic Search', 'source' => 'google', 'medium' => 'organic', 'sessions' => 120, 'new_users' => 80, 'page_views' => 300, 'engaged_sessions' => 60, 'key_events' => 2.5]);
    GoogleAnalyticsDay::factory()->for($this->website)->create(['date' => '2026-12-01', 'channel_group' => 'Email', 'source' => 'newsletter', 'medium' => 'email']);
    $other = Website::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Other site']);

    Livewire::actingAs($this->manager)
        ->withQueryParams(['website' => $this->website->id])
        ->test(WebsiteAnalytics::class)
        ->fillForm(['from' => '2026-12-10', 'until' => '2026-12-15'])
        ->assertSee('GA4 property Acme – GA4 (345678901) · last import 15 Dec 2026, 06:30')
        ->assertSee('The last import failed: Google Analytics could not answer now (503: The service is currently unavailable.). It is tried again on the next import.')
        ->assertSeeInOrder(['Google Analytics', 'GA4 property', 'Sessions', '120', 'Engagement rate', '50.0%', 'Key events', '2.50', 'Organic Search', '100.0%'])
        ->assertSee('Last import')
        ->assertDontSee('newsletter')
        ->fillForm(['from' => '2026-12-12', 'until' => '2026-12-13'])
        ->assertSee('No Google Analytics figures for')
        ->fillForm(['website_id' => $other->id])
        ->assertDontSee('GA4 property')
        ->assertDontSee('No Google Analytics figures for');

    $this->website->forceFill(['google_connection_id' => null, 'ga4_property_id' => null])->save();
    Livewire::actingAs($this->manager)
        ->withQueryParams(['website' => $this->website->id])
        ->test(WebsiteAnalytics::class)
        ->fillForm(['from' => '2026-12-10', 'until' => '2026-12-15'])
        ->assertSeeInOrder(['Engagement rate', '50.0%', 'Organic Search', '100.0%'])
        ->assertDontSee('GA4 property');
});
