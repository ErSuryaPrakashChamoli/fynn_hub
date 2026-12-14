<?php

namespace Database\Factories;

use App\Models\MetaConnection;
use App\Models\MetaPage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<MetaPage>
 */
class MetaPageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'meta_connection_id' => MetaConnection::factory(),
            'page_id' => fake()->unique()->numerify('1##############'),
            'name' => 'FynnEdge',
            'page_access_token' => 'EAAP'.Str::random(60),
            'is_active' => true,
        ];
    }
}
