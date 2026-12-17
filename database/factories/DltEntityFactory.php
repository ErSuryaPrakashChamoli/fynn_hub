<?php

namespace Database\Factories;

use App\Models\DltEntity;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DltEntity>
 */
class DltEntityFactory extends Factory
{
    /**
     * The organisation's own business, with one registered link and
     * call-back number.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => fake()->company(),
            'entity_id' => fake()->unique()->numerify('1101#############'),
            'registered_links' => ['https://acme.example/'],
            'registered_numbers' => ['18001234567'],
        ];
    }
}
