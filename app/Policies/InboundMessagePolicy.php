<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The inbox is evidence: it can be read and replayed, never edited.
 */
class InboundMessagePolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewInboundMessages;
    }

    public function replay(User $user, Model $model): bool
    {
        return $user->hasPermission(Permission::ReplayInboundMessages);
    }

    /**
     * The raw body holds customer personal data.
     */
    public function viewBody(User $user, Model $model): bool
    {
        return $this->viewAny($user) && $user->hasPermission(Permission::RevealContactDetails);
    }
}
