<?php

namespace Database\Factories;

use App\Enums\ImportStatus;
use App\Models\OutcomeImport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutcomeImport>
 */
class OutcomeImportFactory extends Factory
{
    /**
     * Define the model's default state: a finished import whose file was
     * deleted after processing.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'file_name' => fake()->slug(2).'.csv',
            'file_path' => null,
            'file_hash' => hash('sha256', fake()->uuid()),
            'file_size' => fake()->numberBetween(200, 50_000),
            'format' => 'csv',
            'headers' => ['Reference', 'Status', 'Amount'],
            'column_map' => ['reference' => 'Reference', 'milestone' => 'Status', 'amount' => 'Amount', 'date_order' => 'dmy'],
            'status' => ImportStatus::Completed,
        ];
    }

    public function awaitingMapping(): static
    {
        return $this->state(fn (array $attributes) => ['status' => ImportStatus::AwaitingMapping]);
    }
}
