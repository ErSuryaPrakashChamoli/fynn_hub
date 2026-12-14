<?php

use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Filament\Pages\Auth\AcceptInvitation;
use App\Models\Membership;
use App\Models\User;
use App\Services\Platform\MembershipManager;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $owner = User::factory()->role(UserRole::Owner)->create(['name' => 'Asha Owner']);
    [$this->invitation, $this->token] = app(MembershipManager::class)
        ->invite($this->organization, 'riya@example.com', UserRole::Operations, WorkspaceAccess::All, [], $owner);
    Auth::logout();
});

function joinedRole(string $email): ?UserRole
{
    return Membership::query()
        ->where('organization_id', test()->organization->id)
        ->whereHas('user', fn ($query) => $query->where('email', $email))
        ->first()?->role;
}

it('lets a new person create an account and join in one step', function () {
    $this->get(route('filament.admin.invitations.show', ['token' => $this->token]))
        ->assertOk()
        ->assertSee('Join '.$this->organization->name)
        ->assertSee('Asha Owner invited you as Operations');

    Livewire::test(AcceptInvitation::class, ['token' => $this->token])
        ->fillForm(['name' => 'Riya Sharma', 'password' => 'A-strong-passphrase-2026', 'passwordConfirmation' => 'A-strong-passphrase-2026'])
        ->call('accept')
        ->assertHasNoFormErrors()
        ->assertRedirect(Filament::getUrl($this->organization));

    $riya = User::query()->where('email', 'riya@example.com')->sole();

    expect(joinedRole('riya@example.com'))->toBe(UserRole::Operations)
        ->and(Hash::check('A-strong-passphrase-2026', $riya->password))->toBeTrue()
        ->and($riya->email_verified_at)->not->toBeNull()
        ->and($riya->is_platform_admin)->toBeFalse()
        ->and(Auth::id())->toBe($riya->id)
        ->and($this->invitation->fresh()->accepted_by)->toBe($riya->id);
});

it('rejects a weak password without creating the account', function () {
    Livewire::test(AcceptInvitation::class, ['token' => $this->token])
        ->fillForm(['name' => 'Riya Sharma', 'password' => 'short', 'passwordConfirmation' => 'short'])
        ->call('accept')
        ->assertHasFormErrors(['password']);

    expect(User::query()->where('email', 'riya@example.com')->exists())->toBeFalse()
        ->and($this->invitation->fresh()->isPending())->toBeTrue();
});

it('sends a person who already has an account to sign in first', function () {
    User::factory()->create(['email' => 'riya@example.com']);

    Livewire::test(AcceptInvitation::class, ['token' => $this->token])
        ->assertSee('Sign in to accept')
        ->call('accept')
        ->assertNoRedirect()
        ->call('signIn')
        ->assertRedirect(Filament::getLoginUrl());

    expect(joinedRole('riya@example.com'))->toBeNull()
        ->and(session('url.intended'))->toBe(route('filament.admin.invitations.show', ['token' => $this->token]));
});

it('lets the invited person accept once signed in', function () {
    $riya = User::factory()->create(['email' => 'riya@example.com']);

    Livewire::actingAs($riya)
        ->test(AcceptInvitation::class, ['token' => $this->token])
        ->call('accept')
        ->assertRedirect(Filament::getUrl($this->organization));

    expect(joinedRole('riya@example.com'))->toBe(UserRole::Operations);
});

it('does not accept the invitation for someone signed in with another email', function () {
    $mallory = User::factory()->create(['email' => 'mallory@example.com']);

    Livewire::actingAs($mallory)
        ->test(AcceptInvitation::class, ['token' => $this->token])
        ->assertSee('but this invitation is for riya@example.com')
        ->call('accept')
        ->assertNoRedirect();

    expect(Membership::query()->where('user_id', $mallory->id)->exists())->toBeFalse()
        ->and($this->invitation->fresh()->isPending())->toBeTrue();
});

it('explains when the link is no longer valid', function () {
    app(MembershipManager::class)->revoke($this->invitation, User::query()->firstOrFail());

    $this->get(route('filament.admin.invitations.show', ['token' => $this->token]))
        ->assertOk()
        ->assertSee('Invitation not valid');

    $this->get(route('filament.admin.invitations.show', ['token' => 'made-up-token']))
        ->assertOk()
        ->assertSee('Invitation not valid');
});
