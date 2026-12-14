<?php

namespace Database\Factories;

use App\Enums\ProspectSource;
use App\Enums\ProspectStage;
use App\Models\Prospect;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Prospect>
 */
class ProspectFactory extends Factory
{
    /**
     * An open prospect in the current organization.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_name' => fake()->unique()->company(),
            'contact_name' => fake()->name(),
            'contact_email' => fake()->safeEmail(),
            'contact_phone' => '98'.fake()->numerify('########'),
            'industry' => 'Lending',
            'source' => ProspectSource::Referral,
            'stage' => ProspectStage::New,
            'estimated_monthly_value' => 50000,
            'stage_changed_at' => now(),
        ];
    }

    public function stage(ProspectStage $stage): static
    {
        return $this->state(fn (array $attributes) => ['stage' => $stage]);
    }
}
