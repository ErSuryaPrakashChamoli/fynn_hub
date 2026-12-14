<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Deliverable;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * Deliverables: the delivery team works on them; client users follow their
 * own workspaces' work and approve it or ask for changes. Deliverables are
 * cancelled, never deleted.
 */
class DeliverablePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewDelivery) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function view(User $user, Deliverable $deliverable): bool
    {
        return $user->hasPermission(Permission::ViewDelivery) || $this->isClientOf($user, $deliverable);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageDelivery);
    }

    public function update(User $user, Deliverable $deliverable): bool
    {
        return $user->hasPermission(Permission::ManageDelivery);
    }

    /**
     * Approve or ask for changes: the client, or the agency on its behalf.
     */
    public function review(User $user, Deliverable $deliverable): bool
    {
        return $user->hasPermission(Permission::ManageDelivery) || $this->isClientOf($user, $deliverable);
    }

    public function delete(User $user, Deliverable $deliverable): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function isClientOf(User $user, Deliverable $deliverable): bool
    {
        return $user->hasPermission(Permission::UseClientPortal)
            && in_array($deliverable->workspace_id, TenantContext::workspaceIds() ?? [], true);
    }
}
