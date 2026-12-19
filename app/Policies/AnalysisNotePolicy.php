<?php

namespace App\Policies;

use App\Enums\Permission;

/**
 * Analysis notes are for the team: members who see marketing read them,
 * and those who manage it ask for them, check them and delete them. Client
 * users never see them.
 */
class AnalysisNotePolicy extends PermissionPolicy
{
    protected function viewPermission(): Permission
    {
        return Permission::ViewMarketing;
    }

    protected function managePermission(): ?Permission
    {
        return Permission::ManageMarketing;
    }
}
