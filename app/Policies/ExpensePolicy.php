<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Expense;
use App\Models\User;

/**
 * Finance staff see expenses and those who manage finance record them.
 * An expense already charged on an invoice stays as it was billed: remove
 * it from the draft, or void the invoice, to change or delete it.
 */
class ExpensePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::ViewFinance);
    }

    public function view(User $user, Expense $expense): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::ManageFinance);
    }

    public function update(User $user, Expense $expense): bool
    {
        return $user->hasPermission(Permission::ManageFinance) && ! $expense->isBilled();
    }

    public function delete(User $user, Expense $expense): bool
    {
        return $this->update($user, $expense);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
