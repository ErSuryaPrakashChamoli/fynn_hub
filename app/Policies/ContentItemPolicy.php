<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ContentItem;
use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * Content: the team produces and reviews it; client users see their own
 * workspaces' content once it is put in front of them, and approve it or
 * ask for changes. Content is archived, never deleted.
 */
class ContentItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewContent) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function view(User $user, ContentItem $item): bool
    {
        return $user->hasPermission(Permission::ViewContent) || ($this->isClientOf($user, $item) && $item->stage->isClientVisible());
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageContent);
    }

    public function update(User $user, ContentItem $item): bool
    {
        return $user->hasPermission(Permission::ManageContent);
    }

    /**
     * The agency's internal review.
     */
    public function review(User $user, ContentItem $item): bool
    {
        return $user->hasPermission(Permission::ApproveContent);
    }

    /**
     * The client's decision: the client, or an approver on its behalf.
     */
    public function clientReview(User $user, ContentItem $item): bool
    {
        return $user->hasPermission(Permission::ApproveContent) || $this->isClientOf($user, $item);
    }

    /**
     * Scheduling approved content to the client's social accounts.
     */
    public function publish(User $user, ContentItem $item): bool
    {
        return $user->hasPermission(Permission::ManageSocial);
    }

    public function delete(User $user, ContentItem $item): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function isClientOf(User $user, ContentItem $item): bool
    {
        return $user->hasPermission(Permission::UseClientPortal)
            && in_array($item->workspace_id, TenantContext::workspaceIds() ?? [], true);
    }
}
