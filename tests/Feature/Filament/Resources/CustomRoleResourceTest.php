<?php

use App\Enums\Permission;
use App\Enums\Plan;
use App\Enums\UserRole;
use App\Filament\Resources\CustomRoles\Pages\ManageCustomRoles;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\CustomRole;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->organization->update(['plan' => Plan::Agency]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

it('creates and changes a role from the roles screen', function () {
    Livewire::test(ManageCustomRoles::class)
        ->callAction('create', [
            'name' => 'Video editor',
            'description' => 'Cuts reels',
            'permissions' => [Permission::ViewContent->value, Permission::ManageAssets->value],
        ])
        ->assertHasNoActionErrors();

    $role = CustomRole::query()->sole();

    expect($role->grants(Permission::ManageAssets))->toBeTrue();

    Livewire::test(ManageCustomRoles::class)
        ->callAction(TestAction::make('edit')->table($role), [
            'name' => 'Video editor',
            'permissions' => [Permission::ViewContent->value, Permission::ManageAssets->value, Permission::LogTime->value],
        ])
        ->assertHasNoActionErrors();

    expect($role->refresh()->grants(Permission::LogTime))->toBeTrue();
});

it('adds the production roles from the roles screen', function () {
    Livewire::test(ManageCustomRoles::class)
        ->callAction('installStandardRoles')
        ->assertNotified('Added 7 production roles');

    expect(CustomRole::query()->count())->toBe(7);
});

it('refuses to delete a role a member holds', function () {
    $role = CustomRole::factory()->create(['name' => 'Designer']);
    User::factory()->customRole($role)->create();

    Livewire::test(ManageCustomRoles::class)
        ->callAction(TestAction::make('delete')->table($role))
        ->assertNotified('Not saved');

    expect($role->fresh())->not->toBeNull();
});

it('opens the roles screen only to those who manage members, on plans with custom roles', function () {
    $this->get(route('filament.admin.resources.custom-roles.index'))->assertOk();

    $this->actingAs(User::factory()->role(UserRole::Analyst)->create())
        ->get(route('filament.admin.resources.custom-roles.index'))
        ->assertForbidden();

    $this->organization->update(['plan' => Plan::Trial]);

    $this->actingAs($this->admin)
        ->get(route('filament.admin.resources.custom-roles.index'))
        ->assertForbidden();
});

it('gives a new member one of the organization\'s roles and shows its name', function () {
    $role = CustomRole::factory()->create(['name' => 'Social media executive', 'permissions' => [Permission::ViewContent, Permission::ManageSocial]]);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Kabir Rao',
            'email' => 'kabir@example.com',
            'password' => 'A-strong-passphrase-2026',
            'role' => UserRole::Custom->value,
            'custom_role_id' => $role->id,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $member = User::query()->where('email', 'kabir@example.com')->sole();

    expect($member->membershipIn($this->organization)->custom_role_id)->toBe($role->id);

    Livewire::test(ListUsers::class)
        ->assertTableColumnFormattedStateSet('membership_role', 'Social media executive', $member);
});

it('lets a member with a custom role open what its permissions allow, and nothing else', function () {
    $role = CustomRole::factory()->create(['permissions' => [Permission::ViewContent, Permission::ManageContent]]);
    $writer = User::factory()->customRole($role)->create();

    $this->actingAs($writer)->get(route('filament.admin.resources.content-items.index'))->assertOk();
    $this->actingAs($writer)->get(route('filament.admin.resources.leads.index'))->assertForbidden();
    $this->actingAs($writer)->get(route('filament.admin.resources.users.index'))->assertForbidden();
});
