<?php

use App\Enums\ConversionPlatform;
use App\Enums\ConversionResult;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Resources\ConversionDestinations\Pages\ManageConversionDestinations;
use App\Models\ConversionDestination;
use App\Models\GoogleConnection;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Platform\WorkspaceManager;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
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

it('connects a client\'s Google Ads account through a connected Google account, with no secret to enter', function () {
    $google = GoogleConnection::factory()->create(['google_email' => 'ads@agency.example']);

    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->mountAction('connect')
        ->fillForm(['workspace_id' => $this->workspace->id, 'platform' => ConversionPlatform::GoogleAds->value])
        ->assertFormFieldHidden('secret', 'mountedActionSchema0')
        ->assertFormFieldVisible('google_connection_id', 'mountedActionSchema0')
        ->fillForm(['account_id' => '123-456-7890', 'google_connection_id' => $google->id, 'login_account_id' => '', 'stages' => ['received' => '', 'qualified' => '6543210001', 'application' => '', 'approved' => '', 'disbursed' => '6543210003']])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Connected Google Ads 123-456-7890');

    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->assertSee(['Google Ads', 'Through ads@agency.example', 'Qualified → 6543210001']);
    expect(ConversionDestination::query()->sole())
        ->account_id->toBe('1234567890')
        ->secret->toBeNull()
        ->google_connection_id->toBe($google->id)
        ->login_account_id->toBeNull()
        ->stages->toBe(['qualified' => '6543210001', 'disbursed' => '6543210003']);
});

it('offers only Google accounts still connected with access to Google Ads conversions', function (Closure $connection) {
    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->callAction('connect', ['workspace_id' => $this->workspace->id, 'platform' => ConversionPlatform::GoogleAds->value, 'account_id' => '1234567890', 'google_connection_id' => $connection(), 'stages' => ['qualified' => '6543210001']])
        ->assertHasActionErrors(['google_connection_id']);

    expect(ConversionDestination::query()->count())->toBe(0);
})->with([
    'none chosen' => [fn (): ?int => null],
    'disconnected' => [fn (): int => GoogleConnection::factory()->inactive()->create()->id],
    'connected for Google Analytics only' => [fn (): int => GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create()->id],
]);

it('changes the Google account a Google Ads destination sends through, and offers it no secret', function () {
    $destination = ConversionDestination::factory()->googleAds()->create();
    $other = GoogleConnection::factory()->create(['google_email' => 'manager@agency.example']);
    $meta = ConversionDestination::factory()->meta()->create();

    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->assertActionHidden(TestAction::make('secret')->table($destination))
        ->assertActionHidden(TestAction::make('googleAccount')->table($meta))
        ->assertActionVisible(TestAction::make('secret')->table($meta))
        ->callAction(TestAction::make('googleAccount')->table($destination), ['google_connection_id' => $other->id, 'login_account_id' => '999-888-7777'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved '.$destination->label());

    expect($destination->fresh())->google_connection_id->toBe($other->id)->login_account_id->toBe('9998887777');
});

it('checks a Google Ads destination with Google without recording a conversion', function () {
    $destination = ConversionDestination::factory()->googleAds()->create();
    Http::fake(['datamanager.googleapis.com/*' => Http::response(jsonFixture('conversions/data_manager_ingested'))]);

    Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->assertActionHasLabel(TestAction::make('test')->table($destination), 'Check with Google Ads')
        ->callAction(TestAction::make('test')->table($destination))
        ->assertNotified('Nothing wrong found');

    Http::assertSent(fn (Request $request): bool => $request['validateOnly'] === true);
});

it('shows what Google Ads made of the conversions it took, and nothing of the kind for other platforms', function () {
    $googleAds = ConversionDestination::factory()->googleAds()->create();
    ConversionDestination::factory()->meta()->create();
    foreach ([ConversionResult::Accepted, ConversionResult::Accepted, ConversionResult::Refused] as $number => $result) {
        OutboundDelivery::factory()->create([
            'target' => DeliveryTarget::GoogleAdsConversions,
            'idempotency_key' => $googleAds->deliveryKeyPrefix().$number.':qualified',
            'status' => DeliveryStatus::Delivered,
            'result' => $result,
        ]);
    }

    $page = Livewire::actingAs($this->admin)
        ->test(ManageConversionDestinations::class)
        ->assertSee(['3 sent · 0 waiting · 0 not sent · 0 failed', 'Of those sent, Google: 2 accepted · 1 refused · 0 awaited · 0 not known']);

    expect(substr_count($page->html(), 'Of those sent, Google'))->toBe(1);
});

it('is not offered on a plan without paid ads', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs($this->admin)->get(route('filament.admin.resources.conversion-destinations.index'))->assertForbidden();
});
