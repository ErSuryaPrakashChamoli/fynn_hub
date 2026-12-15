<?php

namespace Database\Factories;

use App\Models\AudienceSegment;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AudienceSegment>
 */
class AudienceSegmentFactory extends Factory
{
    /**
     * Define the model's default state: every lead of the workspace.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => fake()->unique()->words(2, true),
            'rules' => [],
        ];
    }
}
