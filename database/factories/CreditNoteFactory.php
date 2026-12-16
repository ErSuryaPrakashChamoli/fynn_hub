<?php

namespace Database\Factories;

use App\Enums\TaxMode;
use App\Models\CreditNote;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CreditNote>
 */
class CreditNoteFactory extends Factory
{
    /**
     * A credit note of ₹1,000 without tax against a new invoice, for lists and
     * permissions. Real credit notes come from App\Services\Finance\CreditNotes.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_id' => Invoice::factory(),
            'workspace_id' => fn (array $attributes): int => Invoice::query()->findOrFail($attributes['invoice_id'])->workspace_id,
            'number' => 'CN/26-27/'.fake()->unique()->numerify('####'),
            'issue_date' => now()->toDateString(),
            'reason' => 'Discount agreed after invoicing',
            'currency' => 'INR',
            'tax_mode' => TaxMode::None,
            'subtotal' => 1000,
            'tax_total' => 0,
            'total' => 1000,
        ];
    }
}
