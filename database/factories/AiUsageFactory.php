<?php

namespace Database\Factories;

use App\Enums\AiOutcome;
use App\Models\AiUsage;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiUsage>
 */
class AiUsageFactory extends Factory
{
    /**
     * A review reply drafted for the default workspace.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'purpose' => 'reputation.reply',
            'provider' => 'anthropic',
            'model' => 'claude-opus-5-5',
            'outcome' => AiOutcome::Succeeded,
            'input_tokens' => fake()->numberBetween(300, 900),
            'output_tokens' => fake()->numberBetween(80, 400),
        ];
    }
}
