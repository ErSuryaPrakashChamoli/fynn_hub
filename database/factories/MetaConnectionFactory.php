<?php

namespace Database\Factories;

use App\Enums\MetaConnectionStatus;
use App\Models\MetaConnection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<MetaConnection>
 */
class MetaConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'FynnEdge Business',
            'business_id' => fake()->numerify('1###############'),
            'access_token' => 'EAAG'.Str::random(60),
            'token_type' => 'system_user',
            'status' => MetaConnectionStatus::Active,
            'is_active' => true,
        ];
    }
}
