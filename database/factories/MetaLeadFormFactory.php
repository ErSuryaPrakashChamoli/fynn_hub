<?php

namespace Database\Factories;

use App\Models\MetaLeadForm;
use App\Models\MetaPage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MetaLeadForm>
 */
class MetaLeadFormFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'meta_page_id' => MetaPage::factory(),
            'form_id' => fake()->unique()->numerify('2##############'),
            'name' => 'Personal loan - '.fake()->word(),
            'status' => 'ACTIVE',
            'is_active' => true,
        ];
    }
}
