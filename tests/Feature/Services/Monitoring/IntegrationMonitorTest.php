<?php

use App\Enums\AlertStatus;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\HealthStatus;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Enums\UserRole;
use App\Filament\Pages\IntegrationMonitoring;
use App\Models\Alert;
use App\Models\InboundMessage;
use App\Models\IntegrationHealthCheck;
use App\Models\Lead;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Monitoring\IntegrationMonitor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->acme = Workspace::factory()->create(['name' => 'Acme']);
});

/**
 * A delivery to the LMS for a lead of the client (or of no client in
 * particular), queued long ago.
 */
function lmsDelivery(?Workspace $client, DeliveryStatus $status): OutboundDelivery
{
    return OutboundDelivery::factory()->create([
        'lead_id' => Lead::factory()->create($client === null ? [] : ['workspace_id' => $client->id])->id,
        'target' => DeliveryTarget::Lms,
        'status' => $status,
        'completed_at' => $status === DeliveryStatus::Failed ? now() : null,
        'created_at' => now()->subDay(),
    ]);
}

function lmsHealth(): IntegrationHealthCheck
{
    return app(IntegrationMonitor::class)->runForCurrentTenant()[Integration::Lms->value];
}

/**
 * @return array<string, string> open alerts' titles by key
 */
function openLmsAlerts(): array
{
    return Alert::query()->where('status', AlertStatus::Open)->where('integration', Integration::Lms)->orderBy('key')->pluck('title', 'key')->all();
}

it('reports the organization\'s LMS alone while no client has its own', function () {
    connectLms();
    Http::fake(['*' => Http::response(['status' => 'ok'])]);

    expect(lmsHealth())
        ->status->toBe(HealthStatus::Up)
        ->message->toBe('LMS API healthy.')
        ->details->toBe(['waiting_deliveries' => 0, 'failed_deliveries_24h' => 0, 'overdue_held_events' => 0]);
});

it('does not take a web page for a healthy LMS', function () {
    connectLms();
    Http::fake(['*' => Http::response('<!doctype html><title>Sign in</title>')]);

    expect(lmsHealth())
        ->status->toBe(HealthStatus::Down)
        ->message->toContain('Check the connection\'s URL')
        ->and(openLmsAlerts())->toBe(['lms.down' => 'The LMS API is not responding']);
});

it('checks each client\'s own LMS apart, with its own alerts and the worst status overall', function () {
    connectLms();
    connectLms(attributes: ['workspace_id' => $this->acme->id, 'base_url' => 'https://acme-lms.example.test']);
    $isAcmeUp = false;
    Http::fake([
        'https://lms.example.test/*' => Http::response(['status' => 'ok']),
        'https://acme-lms.example.test/*' => function () use (&$isAcmeUp) {
            return $isAcmeUp ? Http::response(['status' => 'ok']) : Http::response(['message' => 'Maintenance'], 503);
        },
    ]);

    expect(lmsHealth())
        ->status->toBe(HealthStatus::Down)
        ->message->toBe('LMS API healthy. Acme: LMS answered 503: Maintenance')
        ->details->toMatchArray(['clients' => [['client' => 'Acme', 'status' => 'down', 'waiting_deliveries' => 0, 'failed_deliveries_24h' => 0, 'overdue_held_events' => 0]]])
        ->and(openLmsAlerts())->toBe(['lms.down.client.'.$this->acme->id => 'The LMS API is not responding (Acme)']);

    $isAcmeUp = true;

    expect(lmsHealth()->status)->toBe(HealthStatus::Up)
        ->and(openLmsAlerts())->toBe([]);
});

it('counts waiting, failed and held work for the LMS it is meant for', function () {
    connectLms();
    connectLms(attributes: ['workspace_id' => $this->acme->id, 'base_url' => 'https://acme-lms.example.test']);
    Http::fake(['*' => Http::response(['status' => 'ok'])]);
    lmsDelivery(null, DeliveryStatus::Failed);
    $waiting = lmsDelivery($this->acme, DeliveryStatus::Retrying);
    lmsDelivery($this->acme, DeliveryStatus::Pending);
    InboundMessage::query()->create(['channel' => InboundChannel::LmsEvent, 'external_id' => 'evt-1', 'method' => 'POST', 'path' => 'x', 'body' => '{}', 'status' => InboundStatus::Held, 'lead_id' => $waiting->lead_id, 'available_at' => now()->subHour(), 'received_at' => now()]);

    expect(lmsHealth())
        ->status->toBe(HealthStatus::Degraded)
        ->details->toBe(['waiting_deliveries' => 0, 'failed_deliveries_24h' => 1, 'overdue_held_events' => 0, 'clients' => [['client' => 'Acme', 'status' => 'degraded', 'waiting_deliveries' => 2, 'failed_deliveries_24h' => 0, 'overdue_held_events' => 1]]])
        ->and(openLmsAlerts())->toBe([
            'lms.backlog.client.'.$this->acme->id => 'Leads are waiting too long for the LMS (Acme)',
            'lms.held_events.client.'.$this->acme->id => 'LMS events are waiting for missing sequences (Acme)',
        ]);
});

it('says whose leads wait while a client\'s own LMS is switched off', function () {
    $connection = connectLms(attributes: ['workspace_id' => $this->acme->id, 'is_enabled' => false]);
    $own = connectLms();
    Http::fake(['*' => Http::response(['status' => 'ok'])]);
    lmsDelivery($this->acme, DeliveryStatus::Pending);

    expect(lmsHealth())
        ->status->toBe(HealthStatus::Up)
        ->message->toBe('LMS API healthy. Acme: No enabled LMS connection. 1 delivery(ies) waiting.')
        ->and(openLmsAlerts())->toBe(['lms.not_enabled.client.'.$this->acme->id => 'Leads are waiting for the LMS integration (Acme)'])
        ->and(Alert::query()->sole()->message)->toContain('the client\'s own LMS connection is switched off');

    $own->update(['is_enabled' => false]);
    $connection->update(['is_enabled' => true]);
    OutboundDelivery::query()->update(['status' => DeliveryStatus::Delivered]);

    expect(lmsHealth()->status)->toBe(HealthStatus::Up)
        ->and(openLmsAlerts())->toBe([]);
});

it('checks and lists two clients of the same name apart', function () {
    $namesake = Workspace::factory()->create(['name' => 'Acme']);
    connectLms();
    connectLms(attributes: ['workspace_id' => $this->acme->id, 'base_url' => 'https://acme-lms.example.test']);
    connectLms(attributes: ['workspace_id' => $namesake->id, 'base_url' => 'https://namesake-lms.example.test']);
    Http::fake(['https://acme-lms.example.test/*' => Http::response(status: 503), '*' => Http::response(['status' => 'ok'])]);
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    $health = lmsHealth();

    expect($health->status)->toBe(HealthStatus::Down)
        ->and(array_column($health->details['clients'], 'status'))->toBe(['down', 'up']);

    Livewire::test(IntegrationMonitoring::class)->assertSeeInOrder(['acme-lms.example.test', 'namesake-lms.example.test']);
});

it('lists the clients\' own connections on the monitoring page', function () {
    connectLms();
    connectLms(attributes: ['workspace_id' => $this->acme->id, 'is_enabled' => false]);
    connectWebsite('https://acme.example.test/status', ['workspace_id' => $this->acme->id]);
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());

    Livewire::test(IntegrationMonitoring::class)
        ->assertViewHas('settings', fn (array $settings): bool => array_slice(array_column($settings, 'label'), 0, 5) === ['LMS delivery', 'Website status push', 'LMS delivery: Acme', 'Website status push: Acme', 'Meta app (platform)'])
        ->assertSeeInOrder(['LMS delivery', 'On (', 'lms.example.test', 'Website status push', 'Not connected', 'LMS delivery: Acme', 'Off: eligible leads wait as pending', 'Website status push: Acme', 'acme.example.test']);
});
