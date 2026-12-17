<?php

use App\Enums\UserRole;
use App\Filament\Resources\GoogleConnections\Pages\ManageGoogleConnections;
use App\Models\GoogleConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.google.client_id' => '1234567890-fli.apps.googleusercontent.com',
        'fynnhub.google.client_secret' => 'GOCSPX-test-client-secret',
    ]);
    $this->integrations = User::factory()->role(UserRole::IntegrationAdmin)->create(['name' => 'Ira Integrations']);
});

it('lists connected Google accounts for integration managers and never shows a token', function () {
    GoogleConnection::factory()->create([
        'google_email' => 'ads@agency.example',
        'refresh_token' => '1//0g-secret-refresh',
        'access_token' => 'ya29.secret-access',
        'connected_by_user_id' => $this->integrations->id,
    ]);

    Livewire::actingAs($this->integrations)
        ->test(ManageGoogleConnections::class)
        ->assertOk()
        ->assertSee(['ads@agency.example', 'Google Ads conversions', 'Ira Integrations'])
        ->assertDontSee(['1//0g-secret-refresh', 'ya29.secret-access'])
        ->assertActionHasUrl('connect', route('google.connect', ['organization' => $this->organization->slug]));
});

it('shows what each account lets FLI do', function () {
    GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope, GoogleConnection::SearchConsoleScope)->create(['google_email' => 'reports@agency.example']);
    GoogleConnection::factory()->onlyFor()->create(['google_email' => 'nothing@agency.example']);

    Livewire::actingAs($this->integrations)
        ->test(ManageGoogleConnections::class)
        ->assertSeeInOrder(['reports@agency.example', 'Google Analytics, Search Console'])
        ->assertSeeInOrder(['nothing@agency.example', 'None FLI uses'])
        ->assertDontSee('Google Ads conversions');
});

it('keeps the screen from anyone who does not manage integrations', function () {
    $manager = User::factory()->role(UserRole::AccountManager)->create();

    $this->actingAs($manager)->get(route('filament.admin.resources.google-connections.index'))->assertForbidden();
    expect($manager->can('create', GoogleConnection::class))->toBeFalse()
        ->and($this->integrations->can('delete', GoogleConnection::factory()->create()))->toBeFalse();
});

it('says Google accepts an account after renewing its access', function () {
    $connection = GoogleConnection::factory()->create(['google_email' => 'ads@agency.example']);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.renewed', 'expires_in' => 3599, 'token_type' => 'Bearer'])]);

    Livewire::actingAs($this->integrations)
        ->test(ManageGoogleConnections::class)
        ->callAction(TestAction::make('check')->table($connection))
        ->assertNotified('Google accepts ads@agency.example');

    expect($connection->fresh())->is_active->toBeTrue()->checked_at->not->toBeNull()->last_error->toBeNull();
});

it('says what needs fixing when Google no longer accepts an account', function () {
    $connection = GoogleConnection::factory()->create(['google_email' => 'ads@agency.example']);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

    Livewire::actingAs($this->integrations)
        ->test(ManageGoogleConnections::class)
        ->callAction(TestAction::make('check')->table($connection))
        ->assertNotified('Something needs fixing');

    expect($connection->fresh())->is_active->toBeFalse()->refresh_token->toBeNull();
});

it('disconnects an account, asking Google to forget FLI', function (int $status, ?string $body) {
    $connection = GoogleConnection::factory()->create(['google_email' => 'ads@agency.example']);
    Http::fake(['oauth2.googleapis.com/revoke' => Http::response([], $status)]);

    Livewire::actingAs($this->integrations)
        ->test(ManageGoogleConnections::class)
        ->callAction(TestAction::make('disconnect')->table($connection))
        ->assertNotified(Notification::make()->title('Disconnected ads@agency.example')->body($body)->success());

    expect($connection->fresh())->is_active->toBeFalse()->refresh_token->toBeNull()->access_token->toBeNull();
})->with([
    'Google confirms' => [200, null],
    'Google does not confirm' => [500, 'Google did not confirm; remove FLI under the account\'s third-party access at myaccount.google.com to be sure.'],
]);

it('offers no check or disconnect for an account already disconnected', function () {
    $connection = GoogleConnection::factory()->inactive()->create();

    Livewire::actingAs($this->integrations)
        ->test(ManageGoogleConnections::class)
        ->assertActionHidden(TestAction::make('check')->table($connection))
        ->assertActionHidden(TestAction::make('disconnect')->table($connection));
});
