<?php

namespace Database\Factories;

use App\Enums\DistributionStrategy;
use App\Models\DistributionPolicy;
use App\Models\DistributionPolicyVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Policies made here skip PolicyManager's validation: give them settings
 * PolicyManager would accept. Each is created with its first version.
 *
 * @extends Factory<DistributionPolicy>
 */
class DistributionPolicyFactory extends Factory
{
    /**
     * Define the model's default state: an active catch-all policy that lets
     * the LMS assign.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(3, true),
            'priority' => 100,
            'is_active' => true,
            'strategy' => DistributionStrategy::LmsDirect,
            'settings' => ['max_attempts' => 3],
            'conditions' => [],
            'fallback_strategy' => DistributionStrategy::LmsDirect,
            'current_version' => 1,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (DistributionPolicy $policy): DistributionPolicyVersion => DistributionPolicyVersion::query()->create([
            'distribution_policy_id' => $policy->getKey(),
            'version' => $policy->current_version,
            'strategy' => $policy->strategy,
            'settings' => $policy->settings,
            'conditions' => $policy->conditions,
            'fallback_strategy' => $policy->fallback_strategy,
            'created_at' => now(),
        ]));
    }

    public function fcfs(): static
    {
        return $this->state(fn (array $attributes) => ['strategy' => DistributionStrategy::Fcfs]);
    }

    /**
     * @param  array<string, int>  $weights  factor key => whole percent, summing to 100
     */
    public function weighted(array $weights = ['conversion_rate' => 50, 'approval_rate' => 30, 'capacity_headroom' => 20]): static
    {
        return $this->state(fn (array $attributes) => [
            'strategy' => DistributionStrategy::Weighted,
            'settings' => [
                'max_attempts' => 3,
                'weights' => $weights,
                'minimum_score' => 10,
                'gamma' => 1,
                'ramp_days' => 30,
                'ramp_floor' => 0.25,
                'lookback_days' => 90,
                'minimum_sample' => 5,
            ],
        ]);
    }

    public function openPool(int $claimWindowMinutes = 15, ?int $dailyClaimLimit = null, int $maxPendingClaims = 3): static
    {
        return $this->state(fn (array $attributes) => [
            'strategy' => DistributionStrategy::OpenPool,
            'settings' => [
                'max_attempts' => 3,
                'claim_window_minutes' => $claimWindowMinutes,
                'daily_claim_limit' => $dailyClaimLimit,
                'max_pending_claims' => $maxPendingClaims,
            ],
        ]);
    }

    public function fallback(DistributionStrategy $strategy): static
    {
        return $this->state(fn (array $attributes) => ['fallback_strategy' => $strategy]);
    }

    /**
     * @param  array<string, mixed>  $conditions
     */
    public function withConditions(array $conditions): static
    {
        return $this->state(fn (array $attributes) => ['conditions' => $conditions]);
    }

    /**
     * Only employees the LMS lists in these teams are chosen.
     *
     * @param  list<string>  $teams
     */
    public function teams(array $teams): static
    {
        return $this->state(fn (array $attributes) => ['settings' => [...(array) $attributes['settings'], 'teams' => $teams]]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
