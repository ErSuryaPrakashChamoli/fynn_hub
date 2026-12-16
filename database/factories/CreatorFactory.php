<?php

namespace Database\Factories;

use App\Enums\CreatorPlatform;
use App\Models\Creator;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Creator>
 */
class CreatorFactory extends Factory
{
    /**
     * An active Instagram creator with a usual fee.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $handle = fake()->unique()->userName();

        return [
            'name' => fake()->name(),
            'platform' => CreatorPlatform::Instagram,
            'handle' => Creator::normaliseHandle($handle),
            'profile_url' => 'https://www.instagram.com/'.Creator::normaliseHandle($handle).'/',
            'followers' => 48000,
            'niche' => 'Personal finance',
            'city' => 'Pune',
            'usual_fee' => '25000.00',
            'is_active' => true,
        ];
    }
}
