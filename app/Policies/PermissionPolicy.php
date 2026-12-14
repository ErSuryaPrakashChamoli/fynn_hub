<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps the standard policy abilities to two permissions: one to see a model,
 * one to change it. A null manage permission makes the model read-only.
 */
abstract class PermissionPolicy
{
    abstract protected function viewPermission(): Permission;

    protected function managePermission(): ?Permission
    {
        return null;
    }

    public function viewAny(User $user): bool
    {
        return $user->hasPermission($this->viewPermission());
    }

    public function view(User $user, Model $model): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, Model $model): bool
    {
        return $this->canManage($user);
    }

    public function delete(User $user, Model $model): bool
    {
        return $this->canManage($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->canManage($user);
    }

    protected function canManage(User $user): bool
    {
        $permission = $this->managePermission();

        return $permission !== null && $user->hasPermission($permission);
    }
}
