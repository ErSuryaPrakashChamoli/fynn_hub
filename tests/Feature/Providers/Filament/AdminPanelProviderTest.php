<?php

use App\Models\User;
use Filament\Auth\Pages\Login;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('redirects guests from the dashboard to the login page', function () {
    $response = $this->get(route('filament.admin.pages.dashboard'));

    $response->assertRedirect(route('filament.admin.auth.login'));
});

it('renders the login page as a Livewire component with the custom theme', function () {
    $response = $this->get(route('filament.admin.auth.login'));

    $response->assertOk()
        ->assertSeeLivewire(Login::class)
        ->assertSee(Vite::asset('resources/css/filament/admin/theme.css'));
});

it('signs the admin in and redirects to the dashboard', function () {
    $user = User::factory()->admin()->create();

    Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'password',
        ])
        ->call('authenticate')
        ->assertRedirect(route('filament.admin.pages.dashboard', ['tenant' => $this->organization]));

    $this->assertAuthenticatedAs($user);
});

it('rejects a wrong password and keeps the user signed out', function () {
    $user = User::factory()->admin()->create();

    Livewire::test(Login::class)
        ->fillForm([
            'email' => $user->email,
            'password' => 'wrong-password',
        ])
        ->call('authenticate')
        ->assertHasFormErrors(['email'])
        ->assertNoRedirect();

    $this->assertGuest();
});

it('renders the dashboard for a signed-in admin', function () {
    $user = User::factory()->admin()->create();

    $response = $this->actingAs($user)->get(route('filament.admin.pages.dashboard'));

    $response->assertOk()->assertSee($user->name);
});

it('returns 403 on the dashboard for a signed-in employee', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('filament.admin.pages.dashboard'));

    $response->assertForbidden();
});
