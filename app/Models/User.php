<?php

namespace App\Models;

use App\Concerns\RecordsAuditTrail;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Support\Tenancy\TenantContext;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasDefaultTenant;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

/**
 * A person's FLI account: identity, password and MFA. What the person may do
 * depends on their membership in the organization they are working in
 * (role, workspace access); see Membership. `is_active` disables the account
 * everywhere; `is_platform_admin` grants FLI platform administration
 * (creating organizations, Horizon) but no tenant data by itself.
 */
#[Fillable(['name', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasDefaultTenant, HasTenants
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable, RecordsAuditTrail;

    /**
     * Memberships resolved per organization id during this request.
     *
     * @var array<int, Membership|null>
     */
    private array $resolvedMemberships = [];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_platform_admin' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @return BelongsToMany<Organization, $this, Membership>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'memberships')
            ->using(Membership::class)
            ->withPivot(['id', 'role', 'workspace_access', 'is_active'])
            ->withTimestamps();
    }

    /**
     * An active account may use the panel if it is a platform administrator
     * or holds at least one active membership with access.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if ($this->is_active === false) {
            return false;
        }

        return $this->isPlatformAdmin() || $this->accessibleMemberships()->isNotEmpty();
    }

    /**
     * @return Collection<int, Organization>
     */
    public function getTenants(Panel $panel): Collection
    {
        return $this->accessibleMemberships()->map(fn (Membership $membership): Organization => $membership->organization)->values();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Organization
            && $tenant->isActive()
            && $this->membershipIn($tenant)?->role?->canAccessPanel() === true;
    }

    public function getDefaultTenant(Panel $panel): ?Model
    {
        return $this->getTenants($panel)->first();
    }

    /**
     * Active memberships with panel access in active organizations.
     *
     * @return Collection<int, Membership>
     */
    public function accessibleMemberships(): Collection
    {
        return $this->memberships()
            ->with('organization')
            ->where('is_active', true)
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->role?->canAccessPanel() === true && $membership->organization?->isActive() === true)
            ->sortBy(fn (Membership $membership): string => (string) $membership->organization?->name)
            ->values();
    }

    /**
     * The user's active membership in the organization, if any.
     */
    public function membershipIn(Organization|int|null $organization): ?Membership
    {
        $organizationId = $organization instanceof Organization ? $organization->getKey() : $organization;

        if ($organizationId === null) {
            return null;
        }

        if (! array_key_exists($organizationId, $this->resolvedMemberships)) {
            $this->resolvedMemberships[$organizationId] = $this->memberships()
                ->where('organization_id', $organizationId)
                ->where('is_active', true)
                ->first();
        }

        return $this->resolvedMemberships[$organizationId];
    }

    /**
     * The user's membership in the organization currently being worked in.
     */
    public function currentMembership(): ?Membership
    {
        return $this->membershipIn(TenantContext::id());
    }

    /**
     * The user's role in the current organization.
     */
    public function currentRole(): ?UserRole
    {
        return $this->currentMembership()?->role;
    }

    public function hasPermission(Permission $permission): bool
    {
        return $this->is_active !== false && $this->currentMembership()?->grants($permission) === true;
    }

    public function isPlatformAdmin(): bool
    {
        return $this->is_active !== false && $this->is_platform_admin === true;
    }

    /**
     * Whether the organization is the only one this person belongs to, so
     * its administrators may change their name, email, password or 2FA.
     * Never for platform administrators.
     */
    public function isManagedSolelyBy(Organization|int|null $organization): bool
    {
        $organizationId = $organization instanceof Organization ? $organization->getKey() : $organization;

        if ($organizationId === null || $this->is_platform_admin) {
            return false;
        }

        return array_map(intval(...), $this->memberships()->pluck('organization_id')->all()) === [(int) $organizationId];
    }

    /**
     * Forget memberships resolved earlier in this request (after a change).
     */
    public function forgetResolvedMemberships(): void
    {
        $this->resolvedMemberships = [];
    }

    public function hasMultiFactorAuthentication(): bool
    {
        return filled($this->app_authentication_secret);
    }
}
