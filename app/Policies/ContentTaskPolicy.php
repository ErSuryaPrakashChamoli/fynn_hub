<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ContentTask;
use App\Models\User;

/**
 * Production tasks are the content team's internal work: client users do
 * not see them. Content managers add and change them; the person a task is
 * assigned to can also move it along.
 */
class ContentTaskPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewContent;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageContent;
    }

    /**
     * Moving a task: content managers, and the assignee.
     */
    public function move(User $user, ContentTask $task): bool
    {
        return $this->canManage($user)
            || ($user->hasPermission(Permission::ViewContent) && (int) $task->assignee_user_id === (int) $user->getKey());
    }
}
