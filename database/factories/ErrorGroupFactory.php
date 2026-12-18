<?php

namespace Database\Factories;

use App\Enums\ErrorStatus;
use App\Models\ErrorGroup;
use Illuminate\Database\Eloquent\Factories\Factory;
use RuntimeException;

/**
 * @extends Factory<ErrorGroup>
 */
class ErrorGroupFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fingerprint' => hash('sha256', fake()->unique()->uuid()),
            'type' => RuntimeException::class,
            'message' => fake()->sentence(),
            'location' => 'app/Services/Leads/LeadDistributor.php:120',
            'trace' => 'app/Services/Leads/LeadDistributor.php:120 App\\Services\\Leads\\LeadDistributor->queue()',
            'status' => ErrorStatus::Open,
            'occurrences' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'opened_at' => now(),
        ];
    }
}
