<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Leads arrive only through intake: nobody creates or deletes them in the
 * panel. A team member who may bring leads in can enter one taken by phone
 * or in person, which goes through intake like any other. Operations may
 * requeue them; revealing contact details and reviewing leads are separate
 * permissions.
 */
class LeadPolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewLeads;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageLeads;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * Enter a lead taken by phone, at a walk-in, from a referral or at an
     * event (it still goes through intake).
     */
    public function enter(User $user): bool
    {
        return $user->hasPermission(Permission::ImportLeads);
    }

    public function revealContact(User $user, Lead $lead): bool
    {
        return $user->hasPermission(Permission::RevealContactDetails);
    }

    /**
     * Approve, reject or correct leads in the review queue.
     */
    public function review(User $user, Lead $lead): bool
    {
        return $user->hasPermission(Permission::ReviewLeads);
    }
}
