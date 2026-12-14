<?php

namespace App\Services\Distribution;

use App\Models\DistributionPolicy;
use App\Models\DistributionPolicyVersion;
use App\Models\Lead;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Finds the policy for a lead: the active policy with the lowest priority
 * number whose conditions match (source, product, workspace, schedule).
 * Conditions are read from the policy's current version.
 */
class PolicyResolver
{
    public function resolve(Lead $lead, ?CarbonInterface $at = null): ?DistributionPolicyVersion
    {
        $at ??= now();

        $policies = DistributionPolicy::query()
            ->where('is_active', true)
            ->where('current_version', '>', 0)
            ->with('currentVersion')
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        foreach ($policies as $policy) {
            $version = $policy->currentVersion;

            if ($version !== null && $this->matches((array) $version->conditions, $lead, $at)) {
                return $version;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $conditions
     */
    public function matches(array $conditions, Lead $lead, CarbonInterface $at): bool
    {
        $sourceCodes = array_values(array_filter((array) ($conditions['source_codes'] ?? [])));

        if ($sourceCodes !== [] && ! in_array($lead->source?->code, $sourceCodes, true)) {
            return false;
        }

        $productIds = array_map(intval(...), (array) ($conditions['product_ids'] ?? []));

        if ($productIds !== [] && ! in_array((int) $lead->loan_product_id, $productIds, true)) {
            return false;
        }

        $workspaceIds = array_map(intval(...), (array) ($conditions['workspace_ids'] ?? []));

        if ($workspaceIds !== [] && ! in_array((int) $lead->workspace_id, $workspaceIds, true)) {
            return false;
        }

        $schedule = $conditions['schedule'] ?? null;

        return ! is_array($schedule) || $this->inSchedule($schedule, $at);
    }

    /**
     * Whether a moment falls in a weekly window, in the organization's
     * timezone. A window whose `to` is earlier than its `from` runs past
     * midnight and belongs to the day it starts. On the organization's
     * holidays, `holidays: include` matches all day and `exclude` never.
     *
     * @param  array{days?: list<int|string>, from?: ?string, to?: ?string, holidays?: ?string}  $schedule
     */
    public function inSchedule(array $schedule, CarbonInterface $at): bool
    {
        $organization = TenantContext::organization();
        $timezone = $organization?->timezone ?? config('app.timezone');
        $local = CarbonImmutable::instance($at)->setTimezone($timezone);
        $holidays = $schedule['holidays'] ?? null;

        if ($holidays !== null && $organization?->isHoliday($local) === true) {
            return $holidays === 'include';
        }
        $days = array_map(intval(...), (array) ($schedule['days'] ?? [])) ?: [1, 2, 3, 4, 5, 6, 7];
        $from = self::minutes($schedule['from'] ?? null);
        $to = self::minutes($schedule['to'] ?? null);

        if ($from === null || $to === null || $from === $to) {
            return in_array($local->dayOfWeekIso, $days, true);
        }

        $now = $local->hour * 60 + $local->minute;

        if ($from < $to) {
            return in_array($local->dayOfWeekIso, $days, true) && $now >= $from && $now < $to;
        }

        if ($now >= $from) {
            return in_array($local->dayOfWeekIso, $days, true);
        }

        return $now < $to && in_array($local->subDay()->dayOfWeekIso, $days, true);
    }

    public static function minutes(mixed $time): ?int
    {
        if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $parts) !== 1) {
            return null;
        }

        return (int) $parts[1] * 60 + (int) $parts[2];
    }
}
