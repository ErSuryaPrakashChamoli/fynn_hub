<?php

use App\Enums\Plan;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\OrganizationInvitation;
use App\Services\Platform\MembershipManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->manager = app(MembershipManager::class);
    $this->owner = User::factory()->role(UserRole::Owner)->create();
    $this->admin = User::factory()->role(UserRole::Admin)->create();
});

function membershipOf(User $user): Membership
{
    return Membership::query()->where('user_id', $user->id)->where('organization_id', test()->organization->id)->sole();
}

it('emails an invitation link whose token is stored only as a hash', function () {
    [$invitation, $token] = $this->manager->invite($this->organization, ' Riya@Example.com ', UserRole::Analyst, WorkspaceAccess::All, [], $this->admin);

    expect($invitation->email)->toBe('riya@example.com')
        ->and($invitation->token_hash)->toBe(Invitation::hashToken($token))
        ->and($invitation->token_hash)->not->toBe($token)
        ->and($invitation->isPending())->toBeTrue();

    Notification::assertSentOnDemand(OrganizationInvitation::class, fn (OrganizationInvitation $notification): bool => str_ends_with($notification->acceptUrl, '/invitations/'.$token));
});

it('lets only an owner invite or appoint another owner', function () {
    expect(fn () => $this->manager->invite($this->organization, 'new-owner@example.com', UserRole::Owner, WorkspaceAccess::All, [], $this->admin))
        ->toThrow(ValidationException::class, 'Only an owner');

    $analyst = User::factory()->role(UserRole::Analyst)->create();

    expect(fn () => $this->manager->update(membershipOf($analyst), UserRole::Owner, WorkspaceAccess::All, [], true, $this->admin))
        ->toThrow(ValidationException::class, 'Only an owner');

    $this->manager->update(membershipOf($analyst), UserRole::Owner, WorkspaceAccess::All, [], true, $this->owner);

    expect(membershipOf($analyst)->role)->toBe(UserRole::Owner);
});

it('does not let an administrator demote, deactivate or remove an owner', function () {
    expect(fn () => $this->manager->update(membershipOf($this->owner), UserRole::Analyst, WorkspaceAccess::All, [], true, $this->admin))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->manager->update(membershipOf($this->owner), UserRole::Owner, WorkspaceAccess::All, [], false, $this->admin))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->manager->remove(membershipOf($this->owner), $this->admin))
        ->toThrow(ValidationException::class);

    expect(membershipOf($this->owner))->role->toBe(UserRole::Owner)->is_active->toBeTrue();
});

it('does not let anyone change their own role, access or status', function () {
    expect(fn () => $this->manager->update(membershipOf($this->owner), UserRole::Analyst, WorkspaceAccess::All, [], true, $this->owner))
        ->toThrow(ValidationException::class, 'your own')
        ->and(fn () => $this->manager->remove(membershipOf($this->owner), $this->owner))
        ->toThrow(ValidationException::class);
});

it('counts pending invitations as seats and refuses invitations beyond the plan', function () {
    $this->organization->update(['plan' => Plan::Trial]);

    $this->manager->invite($this->organization, 'third@example.com', UserRole::Analyst, WorkspaceAccess::All, [], $this->owner);

    expect(fn () => $this->manager->invite($this->organization, 'fourth@example.com', UserRole::Analyst, WorkspaceAccess::All, [], $this->owner))
        ->toThrow(ValidationException::class, 'no free seats');

    $this->manager->invite($this->organization, 'third@example.com', UserRole::Operations, WorkspaceAccess::All, [], $this->owner);

    expect(Invitation::query()->where('email', 'third@example.com')->whereNull('revoked_at')->sole()->role)->toBe(UserRole::Operations);
});

it('needs a free seat to reactivate a member', function () {
    $this->organization->update(['plan' => Plan::Trial]);
    $returning = User::factory()->role(UserRole::Analyst)->create();
    $this->manager->update(membershipOf($returning), UserRole::Analyst, WorkspaceAccess::All, [], false, $this->owner);
    [$invitation] = $this->manager->invite($this->organization, 'third@example.com', UserRole::Analyst, WorkspaceAccess::All, [], $this->owner);

    expect(fn () => $this->manager->update(membershipOf($returning), UserRole::Analyst, WorkspaceAccess::All, [], true, $this->owner))
        ->toThrow(ValidationException::class, 'no free seats')
        ->and(membershipOf($returning)->is_active)->toBeFalse();

    $invitation->forceFill(['revoked_at' => now()])->save();
    $this->manager->update(membershipOf($returning), UserRole::Analyst, WorkspaceAccess::All, [], true, $this->owner);

    expect(membershipOf($returning)->is_active)->toBeTrue();
});

it('does not let a deactivated owner act as an owner', function () {
    $formerOwner = User::factory()->role(UserRole::Owner)->create();
    $this->manager->update(membershipOf($formerOwner), UserRole::Owner, WorkspaceAccess::All, [], false, $this->owner);

    expect(fn () => $this->manager->update(membershipOf($this->owner), UserRole::Analyst, WorkspaceAccess::All, [], true, $formerOwner))
        ->toThrow(ValidationException::class, 'Only an owner')
        ->and(fn () => $this->manager->remove(membershipOf($this->owner), $formerOwner))
        ->toThrow(ValidationException::class, 'Only an owner');

    expect(membershipOf($this->owner))->role->toBe(UserRole::Owner)->is_active->toBeTrue();
});

it('offers the client role only on plans with the client portal', function () {
    $this->organization->update(['plan' => Plan::Business]);

    expect(fn () => $this->manager->invite($this->organization, 'client@example.com', UserRole::Client, WorkspaceAccess::All, [], $this->owner))
        ->toThrow(ValidationException::class, 'not included in your plan');
});

it('limits client users to selected workspaces', function () {
    expect(fn () => $this->manager->invite($this->organization, 'client@example.com', UserRole::Client, WorkspaceAccess::All, [], $this->owner))
        ->toThrow(ValidationException::class, 'must be limited to their own workspaces');
});

it('only accepts workspaces of the same organization', function () {
    $foreignWorkspace = TenantContext::run(Organization::factory()->create(), fn (): Workspace => Workspace::query()->sole());

    expect(fn () => $this->manager->invite($this->organization, 'client@example.com', UserRole::Client, WorkspaceAccess::Selected, [$foreignWorkspace->id], $this->owner))
        ->toThrow(ValidationException::class, 'Choose at least one workspace');
});

it('joins the invited person with the invited role and workspaces, once', function () {
    $workspace = Workspace::factory()->create();
    [$invitation, $token] = $this->manager->invite($this->organization, 'riya@example.com', UserRole::Client, WorkspaceAccess::Selected, [$workspace->id], $this->owner);
    $riya = User::factory()->create(['email' => 'riya@example.com']);

    $membership = $this->manager->accept($this->manager->findPending($token), $riya);

    expect($membership)
        ->role->toBe(UserRole::Client)
        ->workspace_access->toBe(WorkspaceAccess::Selected)
        ->and($membership->visibleWorkspaceIds())->toBe([$workspace->id])
        ->and($this->manager->findPending($token))->toBeNull()
        ->and(fn () => $this->manager->accept($invitation->fresh(), $riya))->toThrow(ValidationException::class);
});

it('refuses an invitation accepted from a different email address', function () {
    [, $token] = $this->manager->invite($this->organization, 'riya@example.com', UserRole::Analyst, WorkspaceAccess::All, [], $this->owner);
    $someoneElse = User::factory()->create(['email' => 'mallory@example.com']);

    expect(fn () => $this->manager->accept($this->manager->findPending($token), $someoneElse))
        ->toThrow(ValidationException::class, 'different email');

    expect(Membership::query()->where('user_id', $someoneElse->id)->exists())->toBeFalse();
});

it('forgets revoked and expired invitations', function () {
    [$revoked, $revokedToken] = $this->manager->invite($this->organization, 'revoked@example.com', UserRole::Analyst, WorkspaceAccess::All, [], $this->owner);
    [$expired, $expiredToken] = $this->manager->invite($this->organization, 'expired@example.com', UserRole::Analyst, WorkspaceAccess::All, [], $this->owner);

    $this->manager->revoke($revoked, $this->owner);
    $expired->forceFill(['expires_at' => now()->subMinute()])->save();

    expect($this->manager->findPending($revokedToken))->toBeNull()
        ->and($this->manager->findPending($expiredToken))->toBeNull()
        ->and($this->manager->findPending('not-a-token'))->toBeNull();
});
