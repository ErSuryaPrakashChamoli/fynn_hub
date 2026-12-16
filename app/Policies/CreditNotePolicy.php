<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\CreditNote;
use App\Models\User;

/**
 * Finance staff see every credit note; client users see those for their
 * own clients' invoices (the workspace scope limits the rows). Credit
 * notes are issued from an invoice and never edited or deleted.
 */
class CreditNotePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewFinance) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function view(User $user, CreditNote $creditNote): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, CreditNote $creditNote): bool
    {
        return false;
    }

    public function delete(User $user, CreditNote $creditNote): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
