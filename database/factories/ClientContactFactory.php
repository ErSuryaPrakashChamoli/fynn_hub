<?php

namespace Database\Factories;

use App\Models\ClientContact;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientContact>
 */
class ClientContactFactory extends Factory
{
    /**
     * A contact at the current organization's default workspace.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'name' => fake()->name(),
            'designation' => 'Marketing Head',
            'email' => fake()->safeEmail(),
            'phone' => '98'.fake()->numerify('########'),
        ];
    }
}
