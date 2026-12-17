<?php

namespace App\Models;

use App\Concerns\RecordsAuditTrail;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Support\Tenancy\OrganizationScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A user's place in an organization: role, workspace access, status, and
 * for staff what an hour of their time costs and their weekly hours.
 *
 * Not tenant-scoped on purpose: a user's memberships across organizations
 * must be readable to list the organizations they can switch to. Every
 * query that serves a tenant screen filters by organization explicitly.
 */
#[Fillable(['organization_id', 'user_id', 'role', 'custom_role_id', 'department_id', 'workspace_access', 'is_active', 'invited_by', 'joined_at', 'hourly_cost', 'weekly_capacity_hours'])]
class Membership extends Pivot
{
    use RecordsAuditTrail;

    public $incrementing = true;

    protected $table = 'memberships';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'workspace_access' => WorkspaceAccess::class,
            'is_active' => 'boolean',
            'joined_at' => 'datetime',
            'hourly_cost' => 'decimal:2',
            'weekly_capacity_hours' => 'decimal:2',
        ];
    }

    /**
     * Whether this membership's role allows the permission: the built-in
     * role's list, or for the custom role the organization's own role.
     */
    public function grants(Permission $permission): bool
    {
        if ($this->role === UserRole::Custom) {
            return $this->customRole?->grants($permission) === true;
        }

        return $this->role?->grants($permission) === true;
    }

    /**
     * The role's name as members see it: the custom role's own name.
     */
    public function roleLabel(): string
    {
        return $this->role === UserRole::Custom ? ($this->customRole?->name ?? 'Custom role') : ($this->role?->getLabel() ?? '-');
    }

    public function isRestrictedToWorkspaces(): bool
    {
        return $this->workspace_access === WorkspaceAccess::Selected;
    }

    /**
     * The workspace ids this member may see, or null for all. A role that
     * must be limited (client users) but somehow is not sees nothing.
     *
     * @return list<int>|null
     */
    public function visibleWorkspaceIds(): ?array
    {
        if (! $this->isRestrictedToWorkspaces()) {
            return $this->role?->requiresSelectedWorkspaces() ? [] : null;
        }

        return $this->workspaces()->pluck('workspaces.id')->map(intval(...))->values()->all();
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * Read whatever organization is current: the role always belongs to the
     * membership's own organization (MembershipManager checks it on write).
     *
     * @return BelongsTo<CustomRole, $this>
     */
    public function customRole(): BelongsTo
    {
        return $this->belongsTo(CustomRole::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsToMany<Workspace, $this>
     */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'membership_workspace', 'membership_id', 'workspace_id');
    }
}
