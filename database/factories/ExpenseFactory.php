<?php

namespace Database\Factories;

use App\Enums\ExpenseCategory;
use App\Models\Expense;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Expense>
 */
class ExpenseFactory extends Factory
{
    /**
     * An organization's own software expense in rupees, without tax to
     * claim back, not billable.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'category' => ExpenseCategory::Software,
            'description' => 'Design software subscription',
            'vendor' => 'Canva',
            'spent_on' => now()->toDateString(),
            'currency' => 'INR',
            'amount' => 1180,
            'tax_amount' => 0,
            'billable' => false,
        ];
    }

    /**
     * Spent for a client, to be charged on to them.
     */
    public function billableTo(int $workspaceId): static
    {
        return $this->state(['workspace_id' => $workspaceId, 'billable' => true, 'category' => ExpenseCategory::Production, 'description' => 'Product shoot']);
    }
}
