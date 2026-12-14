<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ClientRequest;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * Client requests: the agency team sees all of them and handles them;
 * client users raise requests and follow those of their own workspaces.
 * Requests are never deleted.
 */
class ClientRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewClients) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function view(User $user, ClientRequest $request): bool
    {
        if ($user->hasPermission(Permission::ViewClients)) {
            return true;
        }

        return $user->hasPermission(Permission::UseClientPortal)
            && in_array($request->workspace_id, TenantContext::workspaceIds() ?? [], true);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageRequests) || $user->hasPermission(Permission::UseClientPortal);
    }

    /**
     * Handling a request (assign, change status) is for the agency.
     */
    public function update(User $user, ClientRequest $request): bool
    {
        return $user->hasPermission(Permission::ManageRequests);
    }

    /**
     * Comment and escalate: the agency, or the client user of its workspace.
     */
    public function participate(User $user, ClientRequest $request): bool
    {
        return $user->hasPermission(Permission::ManageRequests) || ($this->view($user, $request) && $user->hasPermission(Permission::UseClientPortal));
    }

    public function delete(User $user, ClientRequest $request): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
