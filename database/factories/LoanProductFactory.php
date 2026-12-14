<?php

namespace Database\Factories;

use App\Models\LoanProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LoanProduct>
 */
class LoanProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true).' loan';

        return [
            'code' => str($name)->snake()->toString(),
            'name' => str($name)->title()->toString(),
            'lms_code' => 'other',
            'is_active' => true,
            'sort_order' => 0,
        ];
    }
}
