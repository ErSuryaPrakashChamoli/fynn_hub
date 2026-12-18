<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Resources\IntegrationConnections\Pages\ManageIntegrationConnections;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\IntegrationConnection;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Lms\LmsClient;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
});

/**
 * @return array<string, mixed>
 */
function lmsConnectionForm(array $overrides = []): array
{
    return [
        'type' => IntegrationType::Lms->value,
        'provider' => IntegrationProvider::FynnOn->value,
        'name' => 'Production LMS',
        'base_url' => 'https://lms.example.test',
        'api_key' => 'lms-key-plain-value',
        'signing_secret' => 'lms-signing-plain-value',
        'is_enabled' => true,
        ...$overrides,
    ];
}

it('stores a new connection with its secrets encrypted and out of the audit trail', function () {
    Livewire::test(ManageIntegrationConnections::class)
        ->callAction('create', data: lmsConnectionForm())
        ->assertHasNoFormErrors();

    $connection = IntegrationConnection::query()->sole();
    $stored = (string) DB::table('integration_connections')->value('credentials');

    expect($connection)
        ->organization_id->toBe($this->organization->id)
        ->and($connection->credential('api_key'))->toBe('lms-key-plain-value')
        ->and($connection->credential('signing_secret'))->toBe('lms-signing-plain-value')
        ->and($stored)->not->toContain('lms-key-plain-value')
        ->and(json_encode(AuditLog::query()->pluck('properties')))->not->toContain('lms-key-plain-value')
        ->not->toContain('lms-signing-plain-value');
});

it('never shows a stored secret again and keeps it when the field is left blank', function () {
    $connection = connectLms(attributes: ['api_key' => 'kept-api-key', 'signing_secret' => 'kept-signing-secret']);

    Livewire::test(ManageIntegrationConnections::class)
        ->mountAction(TestAction::make('edit')->table($connection))
        ->assertDontSee('kept-api-key')
        ->assertDontSee('kept-signing-secret')
        ->setActionData(['name' => 'Renamed LMS', 'api_key' => '', 'signing_secret' => ''])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($connection->fresh())
        ->name->toBe('Renamed LMS')
        ->and($connection->fresh()->credential('api_key'))->toBe('kept-api-key')
        ->and($connection->fresh()->credential('signing_secret'))->toBe('kept-signing-secret');
});

it('allows one connection of each type per organization', function () {
    connectLms();

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction('create', data: lmsConnectionForm())
        ->assertHasFormErrors(['type' => 'unique']);
});

it('offers no connections on a plan without integrations', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    Livewire::test(ManageIntegrationConnections::class)->assertActionHidden('create');
});

it('refuses URLs that point into a private network outside local development', function () {
    config(['fynnhub.integrations.allow_private_hosts' => false]);

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction('create', data: lmsConnectionForm(['base_url' => 'https://169.254.169.254']))
        ->assertHasFormErrors(['base_url']);

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction('create', data: lmsConnectionForm(['base_url' => 'http://93.184.216.34']))
        ->assertHasFormErrors(['base_url']);

    expect(IntegrationConnection::query()->exists())->toBeFalse();
});

it('tests the LMS connection and records the result', function () {
    $connection = connectLms();
    Http::fake(['lms.example.test/*' => Http::response(['status' => 'ok'])]);

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction(TestAction::make('test')->table($connection));

    expect($connection->fresh())
        ->last_status->toBe('ok')
        ->last_checked_at->not->toBeNull();
});

it('keeps connections away from members without the integrations permission', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->get(route('filament.admin.resources.integration-connections.index'))
        ->assertForbidden();
});

it('switches the LMS assignment API on for distribution strategies', function () {
    $connection = connectLms();

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction(TestAction::make('edit')->table($connection), data: ['settings.assignment_api' => true])
        ->assertHasNoFormErrors();

    expect($connection->fresh()->setting('assignment_api'))->toBeTrue()
        ->and(app(LmsClient::class)->supportsAssignment())->toBeTrue();
});

it('connects a client\'s own LMS next to the organization\'s, once', function () {
    $acme = Workspace::factory()->create(['name' => 'Acme']);
    $own = connectLms();

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction('create', data: lmsConnectionForm(['workspace_id' => $acme->id]))
        ->assertHasNoFormErrors()
        ->assertSee('Every client without its own');

    $connection = IntegrationConnection::query()->whereKeyNot($own->id)->sole();

    expect($connection->workspace_id)->toBe($acme->id);

    Livewire::test(ManageIntegrationConnections::class)
        ->assertTableColumnStateSet('workspace.name', 'Acme', $connection)
        ->callAction('create', data: lmsConnectionForm(['workspace_id' => $acme->id]))
        ->assertHasFormErrors(['type' => 'unique']);

    Livewire::test(ManageIntegrationConnections::class)
        ->mountAction(TestAction::make('edit')->table($connection))
        ->assertFormFieldDisabled('workspace_id')
        ->fillForm(['name' => 'Acme LMS'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($connection->fresh())->name->toBe('Acme LMS')->workspace_id->toBe($acme->id);
});

it('connects an LMS whatever other organizations have connected', function () {
    inAnotherOrganization(fn () => connectLms());

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction('create', data: lmsConnectionForm())
        ->assertHasNoFormErrors();

    expect(IntegrationConnection::query()->count())->toBe(1);
});

it('connects only clients of this organization, and asks for none when there is one', function () {
    Livewire::test(ManageIntegrationConnections::class)->mountAction('create')->assertFormFieldHidden('workspace_id');

    Workspace::factory()->count(2)->create();
    $foreign = inAnotherOrganization(fn (): Workspace => Workspace::factory()->create());

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction('create', data: lmsConnectionForm(['workspace_id' => $foreign->id]))
        ->assertHasFormErrors(['workspace_id']);
});

it('shows a member limited to some clients their connections and the organization\'s', function () {
    [$mine, $theirs] = Workspace::factory()->count(2)->create();
    $own = connectLms();
    $visible = connectLms(attributes: ['workspace_id' => $mine->id]);
    $hidden = connectLms(attributes: ['workspace_id' => $theirs->id]);
    TenantContext::restrictToWorkspaces([$mine->id]);

    Livewire::test(ManageIntegrationConnections::class)
        ->assertCanSeeTableRecords([$own, $visible])
        ->assertCanNotSeeTableRecords([$hidden]);
});

it('tests a client\'s own LMS through its own connection', function () {
    connectLms();
    $connection = connectLms(attributes: ['workspace_id' => Workspace::factory()->create()->id, 'base_url' => 'https://acme-lms.example.test']);
    Http::preventStrayRequests();
    Http::fake(['acme-lms.example.test/*' => Http::response(['status' => 'ok'])]);

    Livewire::test(ManageIntegrationConnections::class)
        ->callAction(TestAction::make('test')->table($connection));

    expect($connection->fresh()->last_status)->toBe('ok');
});

it('warns where the leads go when a client\'s connection is removed, and clears its alerts only', function () {
    [$acme, $other] = Workspace::factory()->count(2)->sequence(['name' => 'Acme'], ['name' => 'Other'])->create();
    $connection = connectLms(attributes: ['workspace_id' => $acme->id]);
    $alerts = app(AlertManager::class);

    foreach (['lms.down', 'lms.down.client.'.$acme->id, 'lms.backlog.client.'.$acme->id, 'lms.down.client.'.$other->id, 'website.status_push_failed.client.'.$acme->id] as $key) {
        $alerts->raise($key, AlertSeverity::Warning, 'Trouble');
    }

    Livewire::test(ManageIntegrationConnections::class)
        ->mountAction(TestAction::make('delete')->table($connection))
        ->assertMountedActionModalSee('Leads of Acme that no LMS holds yet will go to the organization')
        ->callMountedAction();

    expect(IntegrationConnection::query()->exists())->toBeFalse()
        ->and(Alert::query()->where('status', AlertStatus::Open)->orderBy('id')->pluck('key')->all())->toBe(['lms.down', 'lms.down.client.'.$other->id, 'website.status_push_failed.client.'.$acme->id]);
});
