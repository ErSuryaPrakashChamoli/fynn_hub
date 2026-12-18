<?php

namespace Database\Factories;

use App\Enums\ReportDimension;
use App\Enums\ReportMetric;
use App\Models\CustomReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomReport>
 */
class CustomReportFactory extends Factory
{
    /**
     * Define the model's default state: leads and disbursals by source, for
     * every lead.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->words(2, true)).' report',
            'dimension' => ReportDimension::Source,
            'second_dimension' => null,
            'metrics' => [ReportMetric::Leads->value, ReportMetric::Disbursed->value],
            'filters' => [],
        ];
    }
}
