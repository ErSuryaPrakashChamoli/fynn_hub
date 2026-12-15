<?php

namespace Database\Factories;

use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TimeEntry>
 */
class TimeEntryFactory extends Factory
{
    /**
     * Two uncosted hours today by a new member, for the organization itself.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'worked_on' => now()->toDateString(),
            'minutes' => 120,
            'description' => 'Planning',
            'billable' => false,
        ];
    }

    /**
     * Billable time for a client, at an hourly cost in rupees.
     */
    public function forClient(int $workspaceId, ?float $hourlyCost = null): static
    {
        return $this->state([
            'workspace_id' => $workspaceId,
            'billable' => true,
            'hourly_cost' => $hourlyCost,
            'cost_currency' => $hourlyCost === null ? null : 'INR',
        ]);
    }
}
