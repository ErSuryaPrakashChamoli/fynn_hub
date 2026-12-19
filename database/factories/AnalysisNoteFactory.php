<?php

namespace Database\Factories;

use App\Enums\AnalysisKind;
use App\Models\AnalysisNote;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AnalysisNote>
 */
class AnalysisNoteFactory extends Factory
{
    /**
     * An unchecked draft about one client's paid campaigns in November.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'kind' => AnalysisKind::Ads,
            'title' => 'Paid campaigns',
            'period_from' => '2026-11-01',
            'period_until' => '2026-11-30',
            'figures' => [[
                'heading' => 'Campaigns',
                'columns' => ['Campaign', 'Spend', 'Leads'],
                'rows' => [['Home loans', 'INR 45,000.00', 120]],
            ]],
            'body' => 'Home loans brought 120 leads.',
            'created_by_user_id' => User::factory(),
        ];
    }

    public function checked(): static
    {
        return $this->afterMaking(fn (AnalysisNote $note) => $note->forceFill([
            'checked_at' => now(),
            'checked_by_user_id' => User::factory()->create()->getKey(),
        ]));
    }
}
