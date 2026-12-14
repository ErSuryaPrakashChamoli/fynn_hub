<?php

namespace Database\Factories;

use App\Enums\ImportStatus;
use App\Models\LeadImport;
use App\Models\LeadSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeadImport>
 */
class LeadImportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lead_source_id' => LeadSource::factory(),
            'file_name' => 'leads.csv',
            'file_hash' => hash('sha256', fake()->uuid()),
            'file_size' => 1024,
            'format' => 'csv',
            'headers' => ['Name', 'Mobile'],
            'column_map' => ['name' => 'Name', 'mobile' => 'Mobile'],
            'status' => ImportStatus::Completed,
        ];
    }
}
