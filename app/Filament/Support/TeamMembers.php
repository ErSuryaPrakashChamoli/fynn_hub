<?php

namespace App\Filament\Support;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * Options for "assign to" and "account manager" fields: the active members
 * of the current organization whose role (built-in or their own) grants a
 * permission.
 */
class TeamMembers
{
    /**
     * @return array<int, string>
     */
    public static function options(Permission $permission): array
    {
        $roles = array_values(array_filter(UserRole::cases(), fn (UserRole $role): bool => $role->grants($permission)));

        return Membership::query()
            ->where('organization_id', TenantContext::id())
            ->where('is_active', true)
            ->whereIn('role', [...$roles, UserRole::Custom])
            ->with(['user', 'customRole'])
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->grants($permission))
            ->map(fn (Membership $membership): ?User => $membership->user)
            ->filter(fn (?User $user): bool => $user !== null && $user->is_active !== false)
            ->sortBy('name')
            ->mapWithKeys(fn (User $user): array => [$user->getKey() => $user->name])
            ->all();
    }
}
