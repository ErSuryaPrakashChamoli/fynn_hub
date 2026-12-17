<?php

use App\Enums\ConversionPlatform;
use App\Enums\DeliveryStatus;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Resources\ConversionDestinations\Pages\ManageConversionDestinations;
use App\Models\ConversionDestination;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Platform\WorkspaceManager;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    $this->admin = User::factory()->role(UserRole::Admin)->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
});

it('connects a client\'s GA4 property with the recommended lead events, and never shows the secret', function () {
    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->mountAction('connect')
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => ConversionPlatform::Ga4->value])
        ->assertSchemaStateSet(['stages' => ConversionPlatform::Ga4->defaultStages()], 'mountedActionSchema0')
        ->fillForm(['account_id' => 'G-ABC123DEF4', 'secret' => 'Ab1_cD2-eF3gH4iJ'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Connected Google Analytics 4 G-ABC123DEF4');

    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->assertSee(['Google Analytics 4', 'G-ABC123DEF4', 'Lead received → generate_lead', 'Disbursed → close_convert_lead', '0 sent · 0 waiting · 0 not sent · 0 failed'])
        ->assertDontSee('Ab1_cD2-eF3gH4iJ');
    expect(ConversionDestination::query()->sole())
        ->secret->toBe('Ab1_cD2-eF3gH4iJ')
        ->stages->toBe(ConversionPlatform::Ga4->defaultStages());
});

it('shows why a destination was refused and saves nothing', function () {
    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->callAction('connect', ['workspace_id' => $this->workspace->id, 'platform' => ConversionPlatform::Meta->value, 'account_id' => 'pixel', 'secret' => 'EAAG-token', 'stages' => ['received' => 'Lead']])
        ->assertNotified('Not saved');

    expect(ConversionDestination::query()->count())->toBe(0);
});

it('lets marketing staff see the destinations but only integration managers connect or change them', function () {
    $destination = ConversionDestination::factory()->meta()->create();
    $manager = User::factory()->role(UserRole::AccountManager)->create();
    $integrations = User::factory()->role(UserRole::IntegrationAdmin)->create();
    $client = User::factory()->role(UserRole::Client)->create();

    Livewire::actingAs($manager)
        ->test(ManageConversionDestinations::class)
        ->assertOk()
        ->assertActionHidden('connect')
        ->assertActionHidden(TestAction::make('test')->table($destination))
        ->assertActionHidden(TestAction::make('secret')->table($destination))
        ->assertActionHidden(TestAction::make('switchOff')->table($destination));
    Livewire::actingAs($integrations)
        ->test(ManageConversionDestinations::class)
        ->assertActionVisible('connect')
        ->callAction(TestAction::make('switchOff')->table($destination))
        ->assertNotified('Switched off Meta Conversions API '.$destination->account_id);

    expect($destination->fresh()->is_active)->toBeFalse()
        ->and($client->can('viewAny', ConversionDestination::class))->toBeFalse()
        ->and($integrations->can('delete', $destination))->toBeFalse();
});

it('changes a destination\'s stages and amounts from the panel', function () {
    $destination = ConversionDestination::factory()->meta()->create();

    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->callAction(TestAction::make('edit')->table($destination), ['stages' => ['received' => 'Lead', 'qualified' => '', 'application' => '', 'approved' => '', 'disbursed' => 'Converted'], 'send_values' => true, 'test_event_code' => 'TEST12345'])
        ->assertHasNoActionErrors();

    expect($destination->fresh())
        ->stages->toBe(['received' => 'Lead', 'disbursed' => 'Converted'])
        ->send_values->toBeTrue()
        ->test_event_code->toBe('TEST12345');
});

it('reports what GA4\'s validation server found', function () {
    $destination = ConversionDestination::factory()->create();
    Http::fake(['www.google-analytics.com/debug/*' => Http::response(jsonFixture('conversions/ga4_validation_messages'))]);

    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->callAction(TestAction::make('test')->table($destination))
        ->assertNotified('Something needs fixing');

    expect($destination->fresh()->last_error)->toStartWith('Google Analytics found: Event at index: [0]');
});

it('says how many waiting conversions switching off cancelled', function () {
    $destination = ConversionDestination::factory()->create();
    OutboundDelivery::factory()->count(2)->sequence(['idempotency_key' => $destination->deliveryKeyPrefix().'1:received'], ['idempotency_key' => $destination->deliveryKeyPrefix().'2:received'])
        ->create(['target' => $destination->platform->target(), 'event' => 'conversion.received', 'status' => DeliveryStatus::Pending]);

    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->callAction(TestAction::make('switchOff')->table($destination))
        ->assertNotified('Switched off Google Analytics 4 '.$destination->account_id);

    expect(OutboundDelivery::query()->where('status', DeliveryStatus::Cancelled)->count())->toBe(2);
});

it('is not offered on a plan without paid ads', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs($this->admin)->get(route('filament.admin.resources.conversion-destinations.index'))->assertForbidden();
});
