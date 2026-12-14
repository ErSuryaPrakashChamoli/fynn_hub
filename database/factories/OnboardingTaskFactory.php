<?php

namespace Database\Factories;

use App\Models\OnboardingTask;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OnboardingTask>
 */
class OnboardingTaskFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'title' => fake()->sentence(4),
            'sort_order' => 1,
        ];
    }
}
