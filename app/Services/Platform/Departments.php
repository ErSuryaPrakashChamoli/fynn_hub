<?php

namespace App\Services\Platform;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Membership;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sets up the organization's departments: a name unique in the
 * organization, an optional head and the members, each of whom belongs to
 * one department at most (adding a member moves them). Only active team
 * members, never client users, can be head or member.
 */
class Departments
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @param  list<int|string>  $memberUserIds
     */
    public function save(?Department $department, string $name, mixed $headUserId, array $memberUserIds, User $actor): Department
    {
        $name = trim(mb_substr($name, 0, 80));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name the department.']);
        }

        $taken = Department::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($department !== null, fn ($query) => $query->whereKeyNot($department->getKey()))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => "There is already a department called {$name}."]);
        }

        $team = $this->team();
        $memberUserIds = array_values(array_unique(array_map(intval(...), $memberUserIds)));
        $headUserId = filled($headUserId) ? (int) $headUserId : null;

        if (array_diff($memberUserIds, $team->keys()->all()) !== []) {
            throw ValidationException::withMessages(['members' => 'Choose active members of the team.']);
        }

        if ($headUserId !== null && ! $team->has($headUserId)) {
            throw ValidationException::withMessages(['head_user_id' => 'Choose an active member of the team as head.']);
        }

        return DB::transaction(function () use ($department, $name, $headUserId, $memberUserIds, $team, $actor): Department {
            $department ??= new Department;
            $department->fill(['name' => $name, 'head_user_id' => $headUserId])->save();

            Membership::query()
                ->where('organization_id', TenantContext::id())
                ->where('department_id', $department->getKey())
                ->whereNotIn('user_id', $memberUserIds)
                ->update(['department_id' => null]);

            Membership::query()
                ->whereKey($team->only($memberUserIds)->map(fn (Membership $membership): int => (int) $membership->getKey())->values()->all())
                ->update(['department_id' => $department->getKey()]);

            $this->audit->log('department.members_set', "{$name} has ".count($memberUserIds).' member(s)', $department, ['members' => $memberUserIds], $actor);

            return $department;
        });
    }

    /**
     * The organization's active team members, keyed by user id.
     *
     * @return Collection<int, Membership>
     */
    public function team(): Collection
    {
        return Membership::query()
            ->where('organization_id', TenantContext::id())
            ->where('is_active', true)
            ->where('role', '!=', UserRole::Client)
            ->with('user')
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->user !== null && $membership->user->is_active !== false)
            ->keyBy('user_id');
    }
}
