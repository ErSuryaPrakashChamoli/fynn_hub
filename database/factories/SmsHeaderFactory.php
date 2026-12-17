<?php

namespace Database\Factories;

use App\Enums\SmsCategory;
use App\Models\DltEntity;
use App\Models\SmsHeader;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SmsHeader>
 */
class SmsHeaderFactory extends Factory
{
    /**
     * A promotional header of a new entity.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dlt_entity_id' => DltEntity::factory(),
            'header' => fake()->unique()->numerify('######'),
            'category' => SmsCategory::Promotional,
            'is_active' => true,
        ];
    }

    public function service(): static
    {
        return $this->state(['header' => fake()->unique()->lexify('??????'), 'category' => SmsCategory::Service]);
    }
}
