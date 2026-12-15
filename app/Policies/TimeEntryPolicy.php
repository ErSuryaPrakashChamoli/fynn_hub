<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\TimeEntry;
use App\Models\User;

/**
 * Members log and correct their own time; finance viewers see everyone's,
 * and those who manage finance can correct anyone's.
 */
class TimeEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::LogTime) || $user->hasPermission(Permission::ViewFinance);
    }

    public function view(User $user, TimeEntry $entry): bool
    {
        return $this->isOwn($user, $entry) || $user->hasPermission(Permission::ViewFinance);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::LogTime);
    }

    public function update(User $user, TimeEntry $entry): bool
    {
        return $this->isOwn($user, $entry) || $user->hasPermission(Permission::ManageFinance);
    }

    public function delete(User $user, TimeEntry $entry): bool
    {
        return $this->update($user, $entry);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * Seeing everyone's time takes the finance view permission.
     */
    public function viewTeam(User $user): bool
    {
        return $user->hasPermission(Permission::ViewFinance);
    }

    private function isOwn(User $user, TimeEntry $entry): bool
    {
        return $user->hasPermission(Permission::LogTime) && $entry->user_id === $user->getKey();
    }
}
