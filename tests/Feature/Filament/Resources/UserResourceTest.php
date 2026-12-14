<?php

use App\Enums\UserRole;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

it('creates a user and audits it without the password', function () {
    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Riya Sharma',
            'email' => 'riya@example.com',
            'password' => 'A-strong-passphrase-2026',
            'role' => UserRole::Operations->value,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::query()->where('email', 'riya@example.com')->sole();
    $entry = AuditLog::query()->where('action', 'user.created')->whereMorphedTo('subject', $user)->sole();

    expect($user->membershipIn($this->organization)->role)->toBe(UserRole::Operations)
        ->and(Hash::check('A-strong-passphrase-2026', $user->password))->toBeTrue()
        ->and($entry->user_id)->toBe($this->admin->id)
        ->and(json_encode($entry->properties))->not->toContain('A-strong-passphrase-2026');
});

it('keeps the current password when the field is left blank', function () {
    $user = User::factory()->role(UserRole::Analyst)->create(['password' => 'Original-passphrase-1']);

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
        ->fillForm(['name' => 'Renamed', 'password' => ''])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Hash::check('Original-passphrase-1', $user->refresh()->password))->toBeTrue()
        ->and($user->name)->toBe('Renamed');
});

it('deactivates another user', function () {
    $user = User::factory()->role(UserRole::Analyst)->create();

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
        ->fillForm(['is_active' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    $user = $user->fresh();

    expect($user->memberships()->sole()->is_active)->toBeFalse()
        ->and($user->membershipIn($this->organization))->toBeNull()
        ->and($user->canAccessPanel(filament()->getPanel('admin')))->toBeFalse();
});

it('does not let an admin demote or deactivate themselves, even with a forged request', function () {
    Livewire::test(EditUser::class, ['record' => $this->admin->getRouteKey()])
        ->assertFormFieldDisabled('role')
        ->assertFormFieldDisabled('is_active')
        ->set('data.role', UserRole::Employee->value)
        ->set('data.is_active', false)
        ->call('save');

    $membership = $this->admin->fresh()->membershipIn($this->organization);

    expect($membership->role)->toBe(UserRole::Owner)
        ->and($membership->is_active)->toBeTrue();
});

it('resets another user\'s two-factor authentication', function () {
    $user = User::factory()->role(UserRole::Operations)->create();
    $user->forceFill(['app_authentication_secret' => 'SECRETSECRETSECRET'])->saveQuietly();

    Livewire::test(ListUsers::class)
        ->callAction(TestAction::make('resetMultiFactor')->table($user));

    expect($user->refresh()->hasMultiFactorAuthentication())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'user.mfa_reset')->exists())->toBeTrue();
});

it('rejects a weak password', function () {
    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Weak',
            'email' => 'weak@example.com',
            'password' => 'short',
            'role' => UserRole::Analyst->value,
        ])
        ->call('create')
        ->assertHasFormErrors(['password']);
});
