<?php

use App\Enums\UserRole;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('opens a member\'s own profile, outside any organization, with two-factor authentication to set up', function (UserRole $role) {
    Filament::setTenant(null, isQuiet: true);

    $this->actingAs(User::factory()->role($role)->create())
        ->get(route('filament.admin.auth.profile'))
        ->assertOk()
        ->assertSee('Authenticator app')
        ->assertSee(route('filament.admin.tenant'));
})->with([UserRole::Owner, UserRole::Client]);
