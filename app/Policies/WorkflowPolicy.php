<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\WorkflowStatus;
use App\Models\User;
use App\Models\Workflow;

/**
 * A workflow's definition changes only while it is a draft, so every run
 * follows the steps it started with; duplicate it to change it later.
 */
class WorkflowPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, Workflow $workflow): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, Workflow $workflow): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && $workflow->status === WorkflowStatus::Draft;
    }

    public function replicate(User $user, Workflow $workflow): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    /**
     * Switch on, pause, resume or archive.
     */
    public function run(User $user, Workflow $workflow): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, Workflow $workflow): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && $workflow->status === WorkflowStatus::Draft && ! $workflow->runs()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
