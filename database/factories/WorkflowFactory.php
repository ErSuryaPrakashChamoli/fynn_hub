<?php

namespace Database\Factories;

use App\Enums\WorkflowStatus;
use App\Enums\WorkflowTrigger;
use App\Models\Workflow;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Workflow>
 */
class WorkflowFactory extends Factory
{
    /**
     * Define the model's default state: a draft that waits a day after a new
     * lead arrives.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => fake()->unique()->words(3, true),
            'trigger' => WorkflowTrigger::LeadReceived,
            'entry_rules' => [],
            'exit_rules' => [],
            'steps' => [['type' => 'wait', 'amount' => 1, 'unit' => 'days']],
            'status' => WorkflowStatus::Draft,
        ];
    }

    public function active(): static
    {
        return $this->state(['status' => WorkflowStatus::Active])->afterMaking(fn (Workflow $workflow) => $workflow->forceFill(['activated_at' => now()]));
    }
}
