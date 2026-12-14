<?php

namespace Database\Factories;

use App\Enums\OperatingMode;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Models\Organization;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    /**
     * Define the model's default state: an active enterprise business
     * (every feature, no limits) with its default workspace.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'operating_mode' => OperatingMode::Business,
            'status' => OrganizationStatus::Active,
            'plan' => Plan::Enterprise,
            'timezone' => 'Asia/Kolkata',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Organization $organization): Workspace => TenantContext::run($organization, fn (): Workspace => Workspace::query()->create([
            'name' => $organization->name,
            'slug' => 'main',
            'status' => 'active',
            'is_default' => true,
        ])));
    }

    public function agency(): static
    {
        return $this->state(fn (array $attributes) => ['operating_mode' => OperatingMode::Agency, 'plan' => Plan::Agency]);
    }

    public function plan(Plan $plan): static
    {
        return $this->state(fn (array $attributes) => ['plan' => $plan]);
    }

    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => ['status' => OrganizationStatus::Suspended, 'suspended_at' => now()]);
    }
}
