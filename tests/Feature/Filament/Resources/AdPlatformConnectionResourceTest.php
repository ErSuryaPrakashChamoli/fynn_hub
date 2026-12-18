<?php

use App\Enums\UserRole;
use App\Filament\Resources\AdPlatformConnections\Pages\ManageAdPlatformConnections;
use App\Models\AdPlatformConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.linkedin_ads.client_id' => '86fli0linkedin',
        'fynnhub.linkedin_ads.client_secret' => 'WPL_AP1.test-client-secret',
    ]);
    $this->integrations = User::factory()->role(UserRole::IntegrationAdmin)->create(['name' => 'Ira Integrations']);
});

it('lists connected members for integration managers with how long their access lasts, and never shows a token', function () {
    AdPlatformConnection::factory()->create([
        'name' => 'Priya (LinkedIn)',
        'access_token' => 'AQV-secret-access',
        'access_token_expires_at' => CarbonImmutable::parse('2027-02-14 20:00', 'UTC'),
        'connected_by_user_id' => $this->integrations->id,
    ]);
    AdPlatformConnection::factory()->refreshable()->create(['name' => 'Partner member', 'refresh_token' => 'AQX-secret-refresh']);
    AdPlatformConnection::factory()->inactive()->create(['name' => 'Old member', 'checked_at' => now()->subDay(), 'last_error' => 'LinkedIn no longer accepts this sign-in (expired). Connect the member again.']);

    Livewire::actingAs($this->integrations)
        ->test(ManageAdPlatformConnections::class)
        ->assertOk()
        ->assertSeeInOrder(['Priya (LinkedIn)', '15 Feb 2027', 'Ira Integrations'])
        ->assertSeeInOrder(['Partner member', 'Renewed by FLI'])
        ->assertSeeInOrder(['Old member', 'LinkedIn no longer accepts this sign-in (expired). Connect the member again.'])
        ->assertDontSee(['AQV-secret-access', 'AQX-secret-refresh']);
});

it('sends the member to LinkedIn under the name they give', function () {
    Livewire::actingAs($this->integrations)
        ->test(ManageAdPlatformConnections::class)
        ->callAction('connectLinkedIn', data: ['name' => 'Priya & co'])
        ->assertHasNoFormErrors()
        ->assertRedirect(route('ad-platforms.connect', ['platform' => 'linkedin', 'organization' => $this->organization->slug, 'name' => 'Priya & co']));
});

it('asks for a name of up to 100 characters before sending the member to LinkedIn', function (string $name, string $rule) {
    Livewire::actingAs($this->integrations)
        ->test(ManageAdPlatformConnections::class)
        ->callAction('connectLinkedIn', data: ['name' => $name])
        ->assertHasFormErrors(['name' => $rule])
        ->assertNoRedirect();
})->with([
    'no name' => ['', 'required'],
    'a name too long' => [str_repeat('a', 101), 'max'],
]);

it('keeps the screen from anyone who does not manage integrations', function () {
    $manager = User::factory()->role(UserRole::AccountManager)->create();

    $this->actingAs($manager)->get(route('filament.admin.resources.ad-platform-connections.index'))->assertForbidden();
    expect($manager->can('create', AdPlatformConnection::class))->toBeFalse()
        ->and($this->integrations->can('create', AdPlatformConnection::class))->toBeTrue()
        ->and($this->integrations->can('delete', AdPlatformConnection::factory()->create()))->toBeFalse();
});

it('says LinkedIn accepts a member after asking it', function () {
    Http::fake(['api.linkedin.com/rest/adAccountUsers*' => Http::response(jsonFixture('linkedin/ad_account_users'))]);
    $connection = AdPlatformConnection::factory()->create(['name' => 'Priya (LinkedIn)']);

    Livewire::actingAs($this->integrations)
        ->test(ManageAdPlatformConnections::class)
        ->callAction(TestAction::make('check')->table($connection))
        ->assertNotified('LinkedIn accepts Priya (LinkedIn)');

    expect($connection->fresh())->checked_at->toEqual(now())->last_error->toBeNull();
});

it('says what needs fixing when LinkedIn no longer accepts a member', function () {
    Http::fake(['api.linkedin.com/rest/adAccountUsers*' => Http::response(['status' => 401, 'code' => 'REVOKED_ACCESS_TOKEN', 'message' => 'The token used in the request has been revoked by the user'], 401)]);
    $connection = AdPlatformConnection::factory()->create(['name' => 'Priya (LinkedIn)']);

    Livewire::actingAs($this->integrations)
        ->test(ManageAdPlatformConnections::class)
        ->callAction(TestAction::make('check')->table($connection))
        ->assertNotified('Something needs fixing');

    expect($connection->fresh())->is_active->toBeFalse()->access_token->toBeNull();
});

it('disconnects a member, dropping their tokens', function () {
    $connection = AdPlatformConnection::factory()->refreshable()->create(['name' => 'Priya (LinkedIn)']);

    Livewire::actingAs($this->integrations)
        ->test(ManageAdPlatformConnections::class)
        ->callAction(TestAction::make('disconnect')->table($connection))
        ->assertNotified('Disconnected Priya (LinkedIn)');

    expect($connection->fresh())->is_active->toBeFalse()->access_token->toBeNull()->refresh_token->toBeNull();
    Http::assertNothingSent();
});

it('offers no check or disconnect for a member already disconnected', function () {
    $connection = AdPlatformConnection::factory()->inactive()->create();

    Livewire::actingAs($this->integrations)
        ->test(ManageAdPlatformConnections::class)
        ->assertActionHidden(TestAction::make('check')->table($connection))
        ->assertActionHidden(TestAction::make('disconnect')->table($connection));
});
