<?php

namespace App\Policies;

use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Models\Invoice;
use App\Models\User;

/**
 * Finance staff see every invoice; client users see their own clients'
 * invoices once issued (the workspace scope limits them to those).
 * Only drafts change or are deleted; issuing, payments, sending and
 * voiding need the manage permission.
 */
class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewFinance) || $user->hasPermission(Permission::UseClientPortal);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission(Permission::ViewFinance)
            || ($user->hasPermission(Permission::UseClientPortal) && $invoice->status !== InvoiceStatus::Draft);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageFinance);
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission(Permission::ManageFinance) && $invoice->status === InvoiceStatus::Draft;
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission(Permission::ManageFinance) && $invoice->status === InvoiceStatus::Draft;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    /**
     * Issuing, recording and removing payments, sending and voiding.
     */
    public function manage(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission(Permission::ManageFinance);
    }
}
