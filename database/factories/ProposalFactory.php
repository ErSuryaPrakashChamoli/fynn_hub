<?php

namespace Database\Factories;

use App\Enums\ChargeFrequency;
use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Proposal>
 */
class ProposalFactory extends Factory
{
    /**
     * A draft in rupees to a new prospect, valid for 30 days, without
     * lines.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'prospect_id' => Prospect::factory(),
            'title' => 'Digital marketing proposal',
            'status' => ProposalStatus::Draft,
            'currency' => 'INR',
            'valid_until' => now()->addDays(30)->toDateString(),
        ];
    }

    /**
     * One line of quantity × price; a monthly line names a catalogue
     * service.
     */
    public function withLine(ChargeFrequency $frequency = ChargeFrequency::Monthly, float $unitPrice = 40000, float $quantity = 1, ?string $description = null): static
    {
        return $this->afterCreating(function (Proposal $proposal) use ($frequency, $unitPrice, $quantity, $description): void {
            $service = $frequency === ChargeFrequency::Monthly ? Service::factory()->create() : null;

            $proposal->lines()->create([
                'position' => $proposal->lines()->count() + 1,
                'service_id' => $service?->getKey(),
                'description' => $description ?? ($service !== null ? $service->name : 'Brand identity design'),
                'frequency' => $frequency,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
            ]);
        });
    }
}
