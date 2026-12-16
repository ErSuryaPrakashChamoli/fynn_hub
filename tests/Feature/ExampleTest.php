<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('sends visitors from the home page to the panel, which asks guests to sign in', function () {
    $this->get('/')->assertRedirect(route('filament.admin.tenant'));

    $this->followingRedirects()->get('/')->assertOk()->assertSee('Sign in');
});

it('takes a signed-in member from the home page to their organization\'s dashboard', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    $this->followingRedirects()->get('/')->assertOk()->assertSee('Dashboard')->assertSee($this->organization->name)->assertDontSee('Sign in');
});
