<?php

namespace App\Policies;

use App\Enums\CreatorFileKind;
use App\Enums\Permission;
use App\Models\CreatorFile;
use App\Models\User;

/**
 * Files of creator work. A draft that was reviewed and audience evidence
 * stay as a record; brief attachments are removed through the brief.
 */
class CreatorFilePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, CreatorFile $file): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, CreatorFile $file): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, CreatorFile $file): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && $file->kind === CreatorFileKind::Brief;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
