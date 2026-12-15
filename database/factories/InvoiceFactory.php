<?php

namespace Database\Factories;

use App\Enums\InvoiceStatus;
use App\Enums\TaxMode;
use App\Models\Invoice;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    /**
     * A draft in rupees for the default workspace, without lines or tax.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'status' => InvoiceStatus::Draft,
            'currency' => 'INR',
            'tax_mode' => TaxMode::None,
        ];
    }

    /**
     * One line of quantity × price, with its amount worked out at no tax.
     */
    public function withLine(string $description = 'Social media management', float $unitPrice = 40000, float $quantity = 1, float $taxRate = 0): static
    {
        return $this->afterCreating(function (Invoice $invoice) use ($description, $unitPrice, $quantity, $taxRate): void {
            $invoice->lines()->create([
                'position' => $invoice->lines()->count() + 1,
                'description' => $description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'tax_rate' => $taxRate,
            ]);
        });
    }
}
