<?php

namespace Database\Factories;

use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use App\Models\ReportSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportSchedule>
 */
class ReportScheduleFactory extends Factory
{
    /**
     * Define the model's default state: the summary by source, in Excel,
     * every Monday at 08:00, to nobody yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Weekly '.fake()->unique()->word().' summary',
            'report' => ReportType::BySource,
            'format' => ReportFormat::Excel,
            'frequency' => ReportFrequency::Weekly,
            'weekday' => 1,
            'send_hour' => 8,
            'recipient_user_ids' => [],
            'is_active' => true,
        ];
    }
}
