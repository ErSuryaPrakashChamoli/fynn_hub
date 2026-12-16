<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ClientReport;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * Monthly client reports: the team prepares, writes and publishes them;
 * client users read the published reports of their own workspaces.
 * Reports are withdrawn, never deleted.
 */
class ClientReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewClients) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function view(User $user, ClientReport $report): bool
    {
        if ($user->hasPermission(Permission::ViewClients)) {
            return true;
        }

        return $user->hasPermission(Permission::UseClientPortal)
            && $report->isPublished()
            && in_array($report->workspace_id, TenantContext::workspaceIds() ?? [], true);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageClients);
    }

    /**
     * Write, refresh, publish and withdraw.
     */
    public function update(User $user, ClientReport $report): bool
    {
        return $user->hasPermission(Permission::ManageClients);
    }

    public function delete(User $user, ClientReport $report): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
