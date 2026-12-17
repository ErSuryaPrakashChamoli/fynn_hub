<?php

namespace Database\Factories;

use App\Models\WhatsAppNumber;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WhatsAppNumber>
 */
class WhatsAppNumberFactory extends Factory
{
    /**
     * An active number of the default workspace, not yet checked with Meta.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'phone_number_id' => (string) fake()->unique()->numberBetween(100000000000000, 999999999999999),
            'business_account_id' => (string) fake()->numberBetween(100000000000000, 999999999999999),
            'display_phone_number' => '+91 98'.fake()->numerify('### #####'),
            'verified_name' => 'Acme Loans',
            'access_token' => 'EAAG'.fake()->regexify('[A-Za-z0-9]{40}'),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
