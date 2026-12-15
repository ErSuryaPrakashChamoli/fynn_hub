<?php

namespace App\Policies;

use App\Enums\ExperimentStatus;
use App\Enums\Permission;
use App\Models\User;
use App\Models\WebsiteExperiment;

/**
 * Experiments change, and can be removed, only while drafts: once started,
 * visitors keep their variant and the results stay.
 */
class WebsiteExperimentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function view(User $user, WebsiteExperiment $experiment): bool
    {
        return $user->hasPermission(Permission::ViewMarketing);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function update(User $user, WebsiteExperiment $experiment): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && $experiment->status === ExperimentStatus::Draft;
    }

    /**
     * Start or stop.
     */
    public function run(User $user, WebsiteExperiment $experiment): bool
    {
        return $user->hasPermission(Permission::ManageMarketing);
    }

    public function delete(User $user, WebsiteExperiment $experiment): bool
    {
        return $user->hasPermission(Permission::ManageMarketing) && $experiment->status === ExperimentStatus::Draft;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
