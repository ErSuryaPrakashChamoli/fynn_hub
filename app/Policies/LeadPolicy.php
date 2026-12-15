<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Lead;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Leads arrive only through intake: nobody creates or deletes them in the
 * panel. A team member who may bring leads in can enter one taken by phone
 * or in person, which goes through intake like any other. Operations may
 * requeue them; revealing contact details and reviewing leads are separate
 * permissions. Once the person's data is erased, the lead is read-only.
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
     * A lead whose person had their data erased is kept as it is.
     */
    public function update(User $user, Model $model): bool
    {
        return parent::update($user, $model) && ! ($model instanceof Lead && $model->isErased());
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
        return $user->hasPermission(Permission::RevealContactDetails) && ! $lead->isErased();
    }

    /**
     * Export or erase the person's data at their request. Their leads may sit
     * under several clients, so it takes a member who sees every client.
     */
    public function handlePrivacyRequest(User $user, Lead $lead): bool
    {
        return $user->hasPermission(Permission::HandlePrivacyRequests) && TenantContext::workspaceIds() === null && $lead->contact !== null;
    }

    /**
     * Approve, reject or correct leads in the review queue.
     */
    public function review(User $user, Lead $lead): bool
    {
        return $user->hasPermission(Permission::ReviewLeads) && ! $lead->isErased();
    }
}
