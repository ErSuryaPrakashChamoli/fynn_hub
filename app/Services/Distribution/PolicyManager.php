<?php

namespace App\Services\Distribution;

use App\Enums\DistributionStrategy;
use App\Models\DistributionPolicy;
use App\Models\DistributionPolicyVersion;
use App\Models\LeadSource;
use App\Models\LoanProduct;
use App\Models\MarketingCampaign;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditLogger;
use App\Services\Distribution\Factors\FactorRegistry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Creates and changes distribution policies. Validates each strategy's
 * settings (weights add up to exactly 100%) and writes an immutable
 * version whenever the routing rules change.
 */
class PolicyManager
{
    /**
     * Most teams one policy may name, and the longest team name.
     */
    public const int MaxTeams = 50;

    public const int MaxTeamLength = 100;

    public function __construct(private FactorRegistry $factors, private AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  name, description, priority, is_active, strategy, fallback_strategy, settings, conditions
     */
    public function save(?DistributionPolicy $policy, array $data, User $actor): DistributionPolicy
    {
        $strategy = $this->strategy($data['strategy'] ?? null, 'strategy');
        $fallback = $this->strategy($data['fallback_strategy'] ?? DistributionStrategy::LmsDirect->value, 'fallback_strategy');

        if (! in_array($fallback, DistributionStrategy::fallbacks(), true)) {
            throw ValidationException::withMessages(['fallback_strategy' => 'This strategy cannot be a fallback.']);
        }

        if ($fallback === $strategy && $strategy !== DistributionStrategy::LmsDirect) {
            throw ValidationException::withMessages(['fallback_strategy' => 'Choose a fallback different from the main strategy.']);
        }

        $settings = [
            ...$this->settings($fallback, (array) ($data['settings'] ?? [])),
            ...$this->settings($strategy, (array) ($data['settings'] ?? [])),
        ];

        $conditions = $this->conditions((array) ($data['conditions'] ?? []));

        return DB::transaction(function () use ($policy, $data, $actor, $strategy, $fallback, $settings, $conditions): DistributionPolicy {
            $policy ??= new DistributionPolicy(['created_by' => $actor->getKey()]);
            $rulesChanged = ! $policy->exists
                || $policy->strategy !== $strategy
                || $policy->fallback_strategy !== $fallback
                || $policy->settings !== $settings
                || $policy->conditions !== $conditions;

            $policy->fill([
                'name' => (string) $data['name'],
                'description' => $data['description'] ?? null,
                'priority' => max(0, (int) ($data['priority'] ?? 100)),
                'is_active' => (bool) ($data['is_active'] ?? false),
                'strategy' => $strategy,
                'fallback_strategy' => $fallback,
                'settings' => $settings,
                'conditions' => $conditions,
            ]);

            if ($rulesChanged) {
                $policy->current_version++;
            }

            $policy->save();

            if ($rulesChanged) {
                DistributionPolicyVersion::query()->create([
                    'distribution_policy_id' => $policy->getKey(),
                    'version' => $policy->current_version,
                    'strategy' => $strategy,
                    'settings' => $settings,
                    'conditions' => $conditions,
                    'fallback_strategy' => $fallback,
                    'created_by' => $actor->getKey(),
                    'created_at' => now(),
                ]);

                $this->audit->log('distribution_policy.versioned', "Distribution policy \"{$policy->name}\" is now version {$policy->current_version}", $policy, ['version' => $policy->current_version], $actor);
            }

            return $policy;
        });
    }

    /**
     * Brings back an earlier version's rules as a new version (the history
     * stays as it was). The rules are validated again, so a version naming
     * a source or product that no longer exists cannot be restored.
     */
    public function restore(DistributionPolicy $policy, DistributionPolicyVersion $version, User $actor): DistributionPolicy
    {
        if ($version->distribution_policy_id !== $policy->getKey()) {
            throw ValidationException::withMessages(['version' => 'This version belongs to another policy.']);
        }

        return $this->save($policy, [
            'name' => $policy->name,
            'description' => $policy->description,
            'priority' => $policy->priority,
            'is_active' => $policy->is_active,
            'strategy' => $version->strategy,
            'fallback_strategy' => $version->fallback_strategy,
            'settings' => (array) $version->settings,
            'conditions' => (array) $version->conditions,
        ], $actor);
    }

    /**
     * The validated settings a strategy uses (the policy keeps those of its
     * main strategy and of its fallback).
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function settings(DistributionStrategy $strategy, array $settings): array
    {
        $clean = ['max_attempts' => $this->integer($settings, 'max_attempts', 3, 1, 10)];

        if ($strategy->choosesEmployee() && ($teams = $this->teams($settings['teams'] ?? [])) !== []) {
            $clean['teams'] = $teams;
        }

        if ($strategy === DistributionStrategy::Weighted) {
            $weights = array_filter((array) ($settings['weights'] ?? []), fn (mixed $weight): bool => $weight !== null && $weight !== '' && (int) $weight !== 0);
            $unknown = array_diff(array_keys($weights), array_keys($this->factors->all()));

            if ($unknown !== []) {
                throw ValidationException::withMessages(['settings.weights' => 'Unknown factor: '.implode(', ', $unknown).'.']);
            }

            try {
                WeightedScorer::assertValidWeights($weights);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['settings.weights' => $exception->getMessage()]);
            }

            $clean += [
                'weights' => array_map(intval(...), $weights),
                'minimum_score' => $this->number($settings, 'minimum_score', 10, 0, 100),
                'gamma' => $this->number($settings, 'gamma', 1, 0.1, 5),
                'ramp_days' => $this->integer($settings, 'ramp_days', 30, 0, 365),
                'ramp_floor' => $this->number($settings, 'ramp_floor', 0.25, 0, 1),
                'lookback_days' => $this->integer($settings, 'lookback_days', 90, 7, 365),
                'minimum_sample' => $this->integer($settings, 'minimum_sample', 5, 1, 1000),
            ];
        }

        if ($strategy->isPool()) {
            $clean += [
                'claim_window_minutes' => $this->integer($settings, 'claim_window_minutes', 15, 1, 1440),
                'daily_claim_limit' => blank($settings['daily_claim_limit'] ?? null) ? null : $this->integer($settings, 'daily_claim_limit', 20, 1, 500),
                'max_pending_claims' => $this->integer($settings, 'max_pending_claims', 3, 1, 100),
            ];
        }

        if ($strategy === DistributionStrategy::OddHourPool) {
            $releaseAt = $settings['release_at'] ?? TenantContext::organization()?->workingHours()['from'] ?? '09:30';

            if (PolicyResolver::minutes($releaseAt) === null) {
                throw ValidationException::withMessages(['settings.release_at' => 'Use a 24-hour time such as 09:30.']);
            }

            $clean['release_at'] = $releaseAt;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return array<string, mixed>
     */
    public function conditions(array $conditions): array
    {
        $sourceCodes = array_values(array_unique(array_filter(array_map(strval(...), (array) ($conditions['source_codes'] ?? [])))));
        $productIds = array_values(array_unique(array_map(intval(...), array_filter((array) ($conditions['product_ids'] ?? [])))));
        $workspaceIds = array_values(array_unique(array_map(intval(...), array_filter((array) ($conditions['workspace_ids'] ?? [])))));
        $campaignIds = array_values(array_unique(array_map(intval(...), array_filter((array) ($conditions['marketing_campaign_ids'] ?? [])))));

        if (count($sourceCodes) !== LeadSource::query()->whereIn('code', $sourceCodes)->count()) {
            throw ValidationException::withMessages(['conditions.source_codes' => 'Choose sources of this organization.']);
        }

        if (count($productIds) !== LoanProduct::query()->whereKey($productIds)->count()) {
            throw ValidationException::withMessages(['conditions.product_ids' => 'Choose products of this organization.']);
        }

        if (count($workspaceIds) !== Workspace::query()->whereKey($workspaceIds)->count()) {
            throw ValidationException::withMessages(['conditions.workspace_ids' => 'Choose workspaces of this organization.']);
        }

        $campaignWorkspaces = MarketingCampaign::query()->whereKey($campaignIds)->pluck('workspace_id', 'id');

        if (count($campaignIds) !== $campaignWorkspaces->count()) {
            throw ValidationException::withMessages(['conditions.marketing_campaign_ids' => 'Choose campaigns of this organization.']);
        }

        if ($campaignIds !== [] && $workspaceIds !== [] && $campaignWorkspaces->intersect($workspaceIds)->isEmpty()) {
            throw ValidationException::withMessages(['conditions.marketing_campaign_ids' => 'None of these campaigns is for one of the chosen workspaces, so the policy would match no lead.']);
        }

        $schedule = (array) ($conditions['schedule'] ?? []);

        if (filled($schedule['hours'] ?? null)) {
            if (! in_array($schedule['hours'], ['during', 'outside'], true)) {
                throw ValidationException::withMessages(['conditions.schedule.hours' => 'Choose during or outside working hours.']);
            }

            if (TenantContext::organization()?->workingHours() === null) {
                throw ValidationException::withMessages(['conditions.schedule.hours' => 'Set the working hours in Organization settings first.']);
            }

            $schedule = [];
            $hours = $conditions['schedule']['hours'];
        }

        $days = array_values(array_unique(array_map(intval(...), array_filter((array) ($schedule['days'] ?? [])))));
        $from = blank($schedule['from'] ?? null) ? null : $schedule['from'];
        $to = blank($schedule['to'] ?? null) ? null : $schedule['to'];

        $holidays = blank($schedule['holidays'] ?? null) ? null : $schedule['holidays'];

        if ($holidays !== null && ! in_array($holidays, ['include', 'exclude'], true)) {
            throw ValidationException::withMessages(['conditions.schedule.holidays' => 'Choose whether the policy applies on holidays.']);
        }

        if (array_diff($days, [1, 2, 3, 4, 5, 6, 7]) !== []) {
            throw ValidationException::withMessages(['conditions.schedule.days' => 'Days are 1 (Monday) to 7 (Sunday).']);
        }

        if (($from === null) !== ($to === null) || ($from !== null && (PolicyResolver::minutes($from) === null || PolicyResolver::minutes($to) === null))) {
            throw ValidationException::withMessages(['conditions.schedule.from' => 'Give both times of the window as HH:MM, or neither.']);
        }

        return array_filter([
            'source_codes' => $sourceCodes,
            'product_ids' => $productIds,
            'workspace_ids' => $workspaceIds,
            'marketing_campaign_ids' => $campaignIds,
            'schedule' => array_filter(['hours' => $hours ?? null, 'days' => $days, 'from' => $from, 'to' => $to, 'holidays' => $holidays], fn (mixed $value): bool => $value !== null && $value !== []),
        ], fn (array $value): bool => $value !== []);
    }

    /**
     * The teams employees must belong to, as the LMS names them: trimmed,
     * each once whatever its case (the first spelling kept).
     *
     * @return list<string>
     */
    private function teams(mixed $teams): array
    {
        $clean = [];

        foreach (is_array($teams) ? $teams : [$teams] as $team) {
            $name = is_scalar($team) ? trim(preg_replace('/\s+/u', ' ', (string) $team) ?? '') : '';

            if ($name === '') {
                continue;
            }

            if (mb_strlen($name) > self::MaxTeamLength) {
                throw ValidationException::withMessages(['settings.teams' => 'Team names have at most '.self::MaxTeamLength.' characters.']);
            }

            $clean[mb_strtolower($name)] ??= $name;
        }

        if (count($clean) > self::MaxTeams) {
            throw ValidationException::withMessages(['settings.teams' => 'Name at most '.self::MaxTeams.' teams.']);
        }

        return array_values($clean);
    }

    private function strategy(mixed $value, string $field): DistributionStrategy
    {
        $strategy = $value instanceof DistributionStrategy ? $value : DistributionStrategy::tryFrom((string) $value);

        if ($strategy === null || ! in_array($strategy, DistributionStrategy::forPolicies(), true)) {
            throw ValidationException::withMessages([$field => 'Choose a strategy.']);
        }

        return $strategy;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function integer(array $settings, string $key, int $default, int $min, int $max): int
    {
        $value = Arr::get($settings, $key);

        if (blank($value)) {
            return $default;
        }

        if (! is_numeric($value) || (int) $value != $value || (int) $value < $min || (int) $value > $max) {
            throw ValidationException::withMessages(["settings.{$key}" => "Use a whole number from {$min} to {$max}."]);
        }

        return (int) $value;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function number(array $settings, string $key, float $default, float $min, float $max): float
    {
        $value = Arr::get($settings, $key);

        if (blank($value)) {
            return $default;
        }

        if (! is_numeric($value) || (float) $value < $min || (float) $value > $max) {
            throw ValidationException::withMessages(["settings.{$key}" => "Use a number from {$min} to {$max}."]);
        }

        return (float) $value;
    }
}
