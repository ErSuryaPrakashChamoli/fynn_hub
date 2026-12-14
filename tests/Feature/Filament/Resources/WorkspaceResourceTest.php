<?php

use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Resources\Workspaces\Pages\ManageWorkspaces;
use App\Models\User;
use App\Models\Workspace;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
});

it('adds a workspace with a unique slug in the current organization', function () {
    Workspace::factory()->create(['name' => 'Acme Loans', 'slug' => 'acme-loans']);

    Livewire::test(ManageWorkspaces::class)
        ->callAction('create', data: ['name' => 'Acme Loans', 'industry' => 'Lending'])
        ->assertHasNoFormErrors();

    expect(Workspace::query()->where('name', 'Acme Loans')->pluck('slug')->sort()->values()->all())->toBe(['acme-loans', 'acme-loans-2'])
        ->and(Workspace::query()->latest('id')->first()->organization_id)->toBe($this->organization->id);
});

it('stops at the plan\'s workspace limit', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    Livewire::test(ManageWorkspaces::class)
        ->callAction('create', data: ['name' => 'Second brand'])
        ->assertNotified('Not saved');

    expect(Workspace::query()->count())->toBe(1);
});

it('archives a workspace but never the default one', function () {
    $workspace = Workspace::factory()->create();
    $default = Workspace::query()->where('is_default', true)->sole();

    Livewire::test(ManageWorkspaces::class)
        ->assertActionHidden(TestAction::make('archive')->table($default))
        ->callAction(TestAction::make('archive')->table($workspace));

    expect($workspace->fresh()->status)->toBe('archived')
        ->and($default->fresh()->status)->toBe('active');
});
