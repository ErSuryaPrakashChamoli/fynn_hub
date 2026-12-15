<?php

namespace App\Policies;

use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Models\MessageTemplate;
use App\Models\User;

/**
 * A template a campaign has been scheduled with is locked, so a campaign
 * always shows what it sent: duplicate it to change it. Templates a
 * campaign uses are switched off rather than deleted.
 */
class MessageTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, MessageTemplate $template): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, MessageTemplate $template): bool
    {
        return $user->hasPermission(Permission::ManageMarketing)
            && ! $template->campaigns()->where('status', '!=', CampaignStatus::Draft)->exists();
    }

    public function replicate(User $user, MessageTemplate $template): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    /**
     * Send the template to one's own address to check it.
     */
    public function sendTest(User $user, MessageTemplate $template): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, MessageTemplate $template): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && ! $template->campaigns()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
