<?php

namespace Database\Factories;

use App\Enums\ServiceCategory;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Service>
 */
class ServiceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Social media management '.fake()->unique()->numberBetween(1, 99999),
            'category' => ServiceCategory::SocialMediaManagement,
            'default_commitments' => ServiceCategory::SocialMediaManagement->suggestedCommitments(),
            'is_active' => true,
        ];
    }
}
