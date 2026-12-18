<?php

namespace App\Policies;

use App\Models\ErrorGroup;
use App\Models\User;

/**
 * Errors can come from any organization's work, so they are for platform
 * administrators only. They are made by FLI itself and leave by age.
 */
class ErrorGroupPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function view(User $user, ErrorGroup $errorGroup): bool
    {
        return $user->isPlatformAdmin();
    }

    public function update(User $user, ErrorGroup $errorGroup): bool
    {
        return $user->isPlatformAdmin();
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, ErrorGroup $errorGroup): bool
    {
        return false;
    }
}
