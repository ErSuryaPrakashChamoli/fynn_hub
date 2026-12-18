<?php

namespace App\Services\Platform;

use App\Enums\Feature;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\CustomRole;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\OrganizationInvitation;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Who belongs to an organization and with which role. Enforces the seat
 * limit, the client-portal entitlement, owner protection (only owners
 * manage owners; the last owner can never be removed or demoted) and
 * workspace restrictions.
 */
class MembershipManager
{
    public function __construct(private Entitlements $entitlements, private AuditLogger $audit) {}

    /**
     * Invite a person by email. Returns the invitation and the plain token
     * (shown once; only its hash is stored).
     *
     * @param  list<int>  $workspaceIds
     * @return array{0: Invitation, 1: string}
     */
    public function invite(Organization $organization, string $email, UserRole $role, WorkspaceAccess $access, array $workspaceIds, User $inviter, ?CustomRole $customRole = null): array
    {
        $email = Str::lower(trim($email));

        $this->assertCanGrant($organization, $role, $inviter);
        $this->assertCustomRole($organization, $role, $customRole);
        $this->assertWorkspaces($organization, $role, $access, $workspaceIds);

        $existingUser = User::query()->where('email', $email)->first();

        if ($existingUser !== null && Membership::query()->where('organization_id', $organization->getKey())->where('user_id', $existingUser->getKey())->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['email' => 'This person is already a member of the organization.']);
        }

        [$invitation, $token] = DB::transaction(function () use ($organization, $email, $role, $customRole, $access, $workspaceIds, $inviter): array {
            $this->lockOrganization($organization->getKey());
            $this->assertStillMayGrant($organization, $role, $inviter);

            Invitation::query()->withoutGlobalScopes()
                ->where('organization_id', $organization->getKey())
                ->where('email', $email)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            if (! $this->entitlements->canAddSeat($organization)) {
                throw ValidationException::withMessages(['email' => $this->entitlements->refusalToAdd($organization, 'Your plan has no free seats. Remove a member or upgrade the plan.')]);
            }

            $token = Str::random(48);

            $invitation = Invitation::query()->create([
                'organization_id' => $organization->getKey(),
                'email' => $email,
                'role' => $role,
                'custom_role_id' => $customRole?->getKey(),
                'workspace_access' => $access,
                'workspace_ids' => $access === WorkspaceAccess::Selected ? array_values(array_map(intval(...), $workspaceIds)) : null,
                'token_hash' => Invitation::hashToken($token),
                'invited_by' => $inviter->getKey(),
                'expires_at' => now()->addDays((int) config('fynnhub.invitations.expire_after_days')),
            ]);

            $this->audit->log('member.invited', "Invited {$email} as {$invitation->roleLabel()}", $invitation, ['organization_id' => $organization->getKey()], $inviter);

            return [$invitation, $token];
        });

        Notification::route('mail', $email)->notify(new OrganizationInvitation(
            $invitation,
            route('filament.admin.invitations.show', ['token' => $token]),
            $organization->name,
            $inviter->name,
        ));

        return [$invitation, $token];
    }

    /**
     * The pending invitation for a plain token, from any organization.
     */
    public function findPending(string $token): ?Invitation
    {
        $invitation = Invitation::query()->withoutGlobalScopes()->with('organization')->where('token_hash', Invitation::hashToken($token))->first();

        return $invitation !== null && $invitation->isPending() && $invitation->organization?->isActive() ? $invitation : null;
    }

    /**
     * Accept an invitation as the given user, whose email must match.
     */
    public function accept(Invitation $invitation, User $user): Membership
    {
        if (! $invitation->isPending()) {
            throw ValidationException::withMessages(['invitation' => 'This invitation is no longer valid.']);
        }

        if (Str::lower($user->email) !== Str::lower($invitation->email)) {
            throw ValidationException::withMessages(['email' => 'This invitation was sent to a different email address.']);
        }

        return DB::transaction(function () use ($invitation, $user): Membership {
            $locked = Invitation::query()->withoutGlobalScopes()->whereKey($invitation->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $locked->isPending()) {
                throw ValidationException::withMessages(['invitation' => 'This invitation is no longer valid.']);
            }

            $membership = Membership::query()->updateOrCreate(
                ['organization_id' => $locked->organization_id, 'user_id' => $user->getKey()],
                [
                    'role' => $locked->role,
                    'custom_role_id' => $locked->custom_role_id,
                    'workspace_access' => $locked->workspace_access,
                    'is_active' => true,
                    'invited_by' => $locked->invited_by,
                    'joined_at' => now(),
                ],
            );

            $membership->workspaces()->sync($locked->workspace_access === WorkspaceAccess::Selected ? ($locked->workspace_ids ?? []) : []);

            $locked->forceFill(['accepted_at' => now(), 'accepted_by' => $user->getKey()])->save();
            $user->forgetResolvedMemberships();

            $this->audit->log('member.joined', "{$user->email} accepted an invitation as {$locked->roleLabel()}", $membership, ['organization_id' => $locked->organization_id], $user);

            return $membership;
        });
    }

    /**
     * Create an account with a password and add it to the organization (for
     * teams that do not use email invitations). An existing account must be
     * invited instead, so nobody can take over another tenant's user.
     *
     * @param  array{name: string, email: string, password: string}  $identity
     * @param  list<int>  $workspaceIds
     */
    public function createMember(Organization $organization, array $identity, UserRole $role, WorkspaceAccess $access, array $workspaceIds, bool $isActive, User $actor, ?CustomRole $customRole = null): User
    {
        $email = Str::lower(trim($identity['email']));

        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'This person already has an account. Invite them instead.']);
        }

        $this->assertCanGrant($organization, $role, $actor);
        $this->assertCustomRole($organization, $role, $customRole);
        $this->assertWorkspaces($organization, $role, $access, $workspaceIds);

        return DB::transaction(function () use ($organization, $identity, $email, $role, $customRole, $access, $workspaceIds, $isActive, $actor): User {
            $this->lockOrganization($organization->getKey());
            $this->assertStillMayGrant($organization, $role, $actor);

            if (! $this->entitlements->canAddSeat($organization)) {
                throw ValidationException::withMessages(['email' => $this->entitlements->refusalToAdd($organization, 'Your plan has no free seats. Remove a member or upgrade the plan.')]);
            }

            $user = User::query()->create([
                'name' => $identity['name'],
                'email' => $email,
                'password' => $identity['password'],
                'is_active' => true,
            ]);

            $membership = Membership::query()->create([
                'organization_id' => $organization->getKey(),
                'user_id' => $user->getKey(),
                'role' => $role,
                'custom_role_id' => $customRole?->getKey(),
                'workspace_access' => $access,
                'is_active' => $isActive,
                'invited_by' => $actor->getKey(),
                'joined_at' => now(),
            ]);

            $membership->workspaces()->sync($access === WorkspaceAccess::Selected ? $workspaceIds : []);

            return $user;
        });
    }

    public function revoke(Invitation $invitation, User $actor): void
    {
        $invitation->forceFill(['revoked_at' => now()])->save();

        $this->audit->log('member.invitation_revoked', "Invitation for {$invitation->email} revoked", $invitation, [], $actor);
    }

    /**
     * Change a member's role, workspace access and status. Reactivating a
     * member needs a free seat.
     *
     * @param  list<int>  $workspaceIds
     */
    public function update(Membership $membership, UserRole $role, WorkspaceAccess $access, array $workspaceIds, bool $isActive, User $actor, ?CustomRole $customRole = null): Membership
    {
        $organization = $membership->organization;
        $roleChanges = $role !== $membership->role || $customRole?->getKey() !== $membership->custom_role_id;

        if ($membership->user_id === $actor->getKey() && ($roleChanges || ! $isActive || $access !== $membership->workspace_access)) {
            throw ValidationException::withMessages(['role' => 'You cannot change your own role, access or status.']);
        }

        if ($role !== $membership->role) {
            $this->assertCanGrant($organization, $role, $actor);
        }

        $this->assertCustomRole($organization, $role, $customRole);

        $this->assertWorkspaces($organization, $role, $access, $workspaceIds);

        DB::transaction(function () use ($organization, $membership, $role, $customRole, $access, $workspaceIds, $isActive, $actor): void {
            $this->lockOrganization($organization->getKey());
            $current = Membership::query()->whereKey($membership->getKey())->firstOrFail();

            if ($role !== $current->role) {
                $this->assertStillMayGrant($organization, $role, $actor);
            }

            if ($current->role === UserRole::Owner && ($role !== UserRole::Owner || ! $isActive)) {
                $this->assertActorIsOwner($organization, $actor);

                if ($current->is_active) {
                    $this->assertNotLastOwner($current);
                }
            }

            if ($isActive && ! $current->is_active && ! $this->entitlements->canAddSeat($organization)) {
                throw ValidationException::withMessages(['is_active' => $this->entitlements->refusalToAdd($organization, 'Your plan has no free seats. Remove a member or upgrade the plan.')]);
            }

            $membership->forceFill(['role' => $role, 'custom_role_id' => $customRole?->getKey(), 'workspace_access' => $access, 'is_active' => $isActive])->save();
            $membership->workspaces()->sync($access === WorkspaceAccess::Selected ? $workspaceIds : []);
        });

        return $membership->refresh();
    }

    public function remove(Membership $membership, User $actor): void
    {
        if ($membership->user_id === $actor->getKey()) {
            throw ValidationException::withMessages(['member' => 'You cannot remove yourself.']);
        }

        DB::transaction(function () use ($membership, $actor): void {
            $this->lockOrganization($membership->organization_id);

            if ($membership->role === UserRole::Owner) {
                $this->assertActorIsOwner($membership->organization, $actor);
                $this->assertNotLastOwner($membership);
            }

            $membership->workspaces()->detach();
            $membership->delete();
        });

        $this->audit->log('member.removed', 'Member removed from the organization', null, ['organization_id' => $membership->organization_id, 'user_id' => $membership->user_id], $actor);
    }

    /**
     * Serialise changes to the organization's members, so seat and owner
     * counts read after it in the same transaction are current: two admins
     * acting at once cannot both take the last seat or remove the last
     * owner (DEF-22).
     */
    private function lockOrganization(int $organizationId): void
    {
        Organization::query()->whereKey($organizationId)->lockForUpdate()->first();
    }

    private function assertCanGrant(Organization $organization, UserRole $role, User $actor): void
    {
        if ($role === UserRole::Owner) {
            $this->assertActorIsOwner($organization, $actor);
        }

        if ($role === UserRole::Client && ! $this->entitlements->allows(Feature::ClientPortal, $organization)) {
            throw ValidationException::withMessages(['role' => 'Client users are not included in your plan.']);
        }
    }

    /**
     * The custom role goes with the `custom` role and nothing else, and must
     * be one of this organization's own roles on a plan that has them.
     */
    private function assertCustomRole(Organization $organization, UserRole $role, ?CustomRole $customRole): void
    {
        if ($role !== UserRole::Custom) {
            if ($customRole !== null) {
                throw ValidationException::withMessages(['custom_role_id' => 'Only the custom role takes one of your roles.']);
            }

            return;
        }

        if ($customRole === null || $customRole->organization_id !== $organization->getKey()) {
            throw ValidationException::withMessages(['custom_role_id' => 'Choose one of your roles.']);
        }

        if (! $this->entitlements->allows(Feature::CustomRoles, $organization)) {
            throw ValidationException::withMessages(['custom_role_id' => 'Custom roles are not included in your plan.']);
        }
    }

    /**
     * Repeat the owner check under the organization lock: an owner demoted
     * while their request was on its way cannot grant the owner role.
     */
    private function assertStillMayGrant(Organization $organization, UserRole $role, User $actor): void
    {
        if ($role === UserRole::Owner) {
            $this->assertActorIsOwner($organization, $actor);
        }
    }

    /**
     * Read afresh, not from the actor's cached memberships: an owner demoted
     * or deactivated a moment ago no longer acts as one.
     */
    private function assertActorIsOwner(Organization $organization, User $actor): void
    {
        $membership = Membership::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $actor->getKey())
            ->where('is_active', true)
            ->first();

        if ($membership?->role !== UserRole::Owner) {
            throw ValidationException::withMessages(['role' => 'Only an owner can grant, change or remove the owner role.']);
        }
    }

    private function assertNotLastOwner(Membership $membership): void
    {
        $otherOwners = Membership::query()
            ->where('organization_id', $membership->organization_id)
            ->where('role', UserRole::Owner)
            ->where('is_active', true)
            ->whereKeyNot($membership->getKey())
            ->exists();

        if (! $otherOwners) {
            throw ValidationException::withMessages(['role' => 'An organization must keep at least one active owner.']);
        }
    }

    /**
     * @param  list<int>  $workspaceIds
     */
    private function assertWorkspaces(Organization $organization, UserRole $role, WorkspaceAccess $access, array $workspaceIds): void
    {
        if ($role->requiresSelectedWorkspaces() && $access !== WorkspaceAccess::Selected) {
            throw ValidationException::withMessages(['workspace_access' => 'Client users must be limited to their own workspaces.']);
        }

        if ($access !== WorkspaceAccess::Selected) {
            return;
        }

        $valid = Workspace::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->whereIn('id', $workspaceIds)->count();

        if ($workspaceIds === [] || $valid !== count(array_unique($workspaceIds))) {
            throw ValidationException::withMessages(['workspaces' => 'Choose at least one workspace of this organization.']);
        }
    }
}
