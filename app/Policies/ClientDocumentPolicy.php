<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ClientDocument;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * The agency team sees every client document; prospect documents belong
 * to the sales pipeline. A client user may open a document only when it is
 * shared with clients and belongs to one of their workspaces.
 */
class ClientDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewClients) || $user->hasPermission(Permission::ManageProspects);
    }

    public function view(User $user, ClientDocument $document): bool
    {
        if ($user->hasPermission(Permission::ViewClients) && $document->workspace_id !== null) {
            return true;
        }

        if ($user->hasPermission(Permission::ManageProspects) && $document->prospect_id !== null) {
            return true;
        }

        return $user->hasPermission(Permission::UseClientPortal)
            && $document->shared_with_client
            && $document->workspace_id !== null
            && in_array($document->workspace_id, TenantContext::workspaceIds() ?? [], true);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageClients) || $user->hasPermission(Permission::ManageProspects);
    }

    public function update(User $user, ClientDocument $document): bool
    {
        return $document->workspace_id !== null
            ? $user->hasPermission(Permission::ManageClients)
            : $user->hasPermission(Permission::ManageProspects);
    }

    public function delete(User $user, ClientDocument $document): bool
    {
        return $this->update($user, $document);
    }
}
