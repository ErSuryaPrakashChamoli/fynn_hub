<?php

namespace Database\Factories;

use App\Enums\CreatorPlatform;
use App\Models\Creator;
use App\Models\CreatorProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CreatorProfile>
 */
class CreatorProfileFactory extends Factory
{
    /**
     * A YouTube channel of a new creator.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $handle = Creator::normaliseHandle(fake()->unique()->userName());

        return [
            'creator_id' => Creator::factory(),
            'platform' => CreatorPlatform::YouTube,
            'handle' => $handle,
            'profile_url' => 'https://www.youtube.com/@'.$handle,
            'followers' => 12000,
        ];
    }
}
