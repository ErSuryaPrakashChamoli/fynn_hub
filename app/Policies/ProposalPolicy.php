<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Proposal;
use App\Models\User;

/**
 * Proposals are part of the sales pipeline: only people who sell see and
 * prepare them. Only drafts change or are deleted; a sent proposal is
 * answered, withdrawn or copied.
 */
class ProposalPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ManageProspects);
    }

    public function view(User $user, Proposal $proposal): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageProspects);
    }

    public function update(User $user, Proposal $proposal): bool
    {
        return $user->hasPermission(Permission::ManageProspects) && $proposal->isEditable();
    }

    public function delete(User $user, Proposal $proposal): bool
    {
        return $this->update($user, $proposal);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
