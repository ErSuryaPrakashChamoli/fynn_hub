<?php

namespace App\Services\Distribution;

use App\Models\DistributionPolicy;
use App\Models\DistributionPolicyVersion;
use App\Models\Lead;
use App\Models\MarketingCampaign;
use App\Services\Marketing\CampaignLeadMatcher;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Finds the policy for a lead: the active policy with the lowest priority
 * number whose conditions match (source, product, workspace, schedule,
 * cross-channel campaign). Conditions are read from the policy's current
 * version. Between active policies of equal priority that can match the
 * same lead, the older one wins; overlapping() finds them so the panel can
 * warn.
 */
class PolicyResolver
{
    public function __construct(private CampaignLeadMatcher $campaigns) {}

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

        if (is_array($schedule) && ! $this->inSchedule($schedule, $at)) {
            return false;
        }

        $campaignIds = array_map(intval(...), (array) ($conditions['marketing_campaign_ids'] ?? []));

        return $campaignIds === [] || $this->campaigns->countsForAny($lead, $campaignIds);
    }

    /**
     * Whether a moment falls in a weekly window, in the organization's
     * timezone. A window whose `to` is earlier than its `from` runs past
     * midnight and belongs to the day it starts. On the organization's
     * holidays, `holidays: include` matches all day and `exclude` never.
     * `hours: during` or `outside` follows the organization's working hours
     * instead, holidays being outside them; neither matches while it has
     * set none.
     *
     * @param  array{days?: list<int|string>, from?: ?string, to?: ?string, holidays?: ?string, hours?: ?string}  $schedule
     */
    public function inSchedule(array $schedule, CarbonInterface $at): bool
    {
        $organization = TenantContext::organization();

        if (isset($schedule['hours'])) {
            $workingHours = $organization?->workingHours();

            return $workingHours !== null && $this->inSchedule([...$workingHours, 'holidays' => 'exclude'], $at) === ($schedule['hours'] === 'during');
        }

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

    /**
     * Other active policies with the same priority that can match a lead
     * this policy matches, oldest first. None for an inactive policy.
     *
     * @return Collection<int, DistributionPolicy>
     */
    public function overlapping(DistributionPolicy $policy): Collection
    {
        if (! $policy->is_active || $policy->current_version < 1) {
            return new Collection;
        }

        return DistributionPolicy::query()
            ->where('is_active', true)
            ->where('current_version', '>', 0)
            ->where('priority', $policy->priority)
            ->whereKeyNot($policy->getKey())
            ->orderBy('id')
            ->get()
            ->filter(fn (DistributionPolicy $other): bool => $this->conditionsOverlap((array) $policy->conditions, (array) $other->conditions))
            ->values();
    }

    /**
     * Whether one lead can meet both sets of conditions: each list of
     * sources, products and campaigns is open in one set or shares a value
     * with the other, so are the clients the leads can come from (a
     * campaign's leads come from its client), and the weekly windows share
     * a moment. Two schedules can also meet on a holiday when one applies
     * all day on holidays and neither excludes them. Different campaigns
     * count as taking different leads.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     */
    public function conditionsOverlap(array $first, array $second): bool
    {
        $firstWorkspaces = $this->workspacesOf($first);
        $secondWorkspaces = $this->workspacesOf($second);

        if ($firstWorkspaces === [] || $secondWorkspaces === [] || ($firstWorkspaces !== null && $secondWorkspaces !== null && array_intersect($firstWorkspaces, $secondWorkspaces) === [])) {
            return false;
        }

        foreach (['source_codes', 'product_ids', 'marketing_campaign_ids'] as $list) {
            $firstValues = array_map(strval(...), (array) ($first[$list] ?? []));
            $secondValues = array_map(strval(...), (array) ($second[$list] ?? []));

            if ($firstValues !== [] && $secondValues !== [] && array_intersect($firstValues, $secondValues) === []) {
                return false;
            }
        }

        $firstSchedule = (array) ($first['schedule'] ?? []);
        $secondSchedule = (array) ($second['schedule'] ?? []);
        $workingHours = isset($firstSchedule['hours']) || isset($secondSchedule['hours']) ? TenantContext::organization()?->workingHours() : null;
        $firstIntervals = self::weeklyIntervals($firstSchedule, $workingHours);
        $secondIntervals = self::weeklyIntervals($secondSchedule, $workingHours);

        if ($firstIntervals === [] || $secondIntervals === []) {
            return false;
        }

        $holidayRules = [self::holidayRule($firstSchedule), self::holidayRule($secondSchedule)];

        if (in_array('include', $holidayRules, true) && ! in_array('exclude', $holidayRules, true)) {
            return true;
        }

        foreach ($firstIntervals as [$start, $end]) {
            foreach ($secondIntervals as [$otherStart, $otherEnd]) {
                if ($start < $otherEnd && $otherStart < $end) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The clients a policy's leads can come from: its workspaces, narrowed
     * to those of its campaigns. Null when open to every client; empty when
     * no lead can meet both conditions.
     *
     * @param  array<string, mixed>  $conditions
     * @return list<int>|null
     */
    private function workspacesOf(array $conditions): ?array
    {
        $workspaceIds = array_map(intval(...), (array) ($conditions['workspace_ids'] ?? []));
        $campaignIds = array_map(intval(...), (array) ($conditions['marketing_campaign_ids'] ?? []));

        if ($campaignIds === []) {
            return $workspaceIds === [] ? null : $workspaceIds;
        }

        $campaignWorkspaces = array_map(intval(...), MarketingCampaign::query()->whereKey($campaignIds)->distinct()->pluck('workspace_id')->all());

        return $workspaceIds === [] ? $campaignWorkspaces : array_values(array_intersect($workspaceIds, $campaignWorkspaces));
    }

    /**
     * The minutes of the week a schedule covers, counted from Monday 00:00,
     * as [start, end) pairs. A window past midnight belongs to the day it
     * starts; Sunday's runs on into Monday morning. A schedule following
     * the working hours covers them or the rest of the week, and nothing
     * while none are set.
     *
     * @param  array{days?: list<int|string>, from?: ?string, to?: ?string, hours?: ?string}  $schedule
     * @param  array{days: list<int>, from: string, to: string}|null  $workingHours
     * @return list<array{int, int}>
     */
    private static function weeklyIntervals(array $schedule, ?array $workingHours): array
    {
        if (isset($schedule['hours'])) {
            $worked = $workingHours === null ? [] : self::weeklyIntervals($workingHours, null);

            return $schedule['hours'] === 'during' || $worked === [] ? $worked : self::restOfWeek($worked);
        }

        $days = array_map(intval(...), (array) ($schedule['days'] ?? [])) ?: [1, 2, 3, 4, 5, 6, 7];
        $from = self::minutes($schedule['from'] ?? null);
        $to = self::minutes($schedule['to'] ?? null);
        $intervals = [];

        foreach ($days as $day) {
            $dayStart = ($day - 1) * 1440;

            if ($from === null || $to === null || $from === $to) {
                $intervals[] = [$dayStart, $dayStart + 1440];
            } elseif ($from < $to) {
                $intervals[] = [$dayStart + $from, $dayStart + $to];
            } else {
                $intervals[] = [$dayStart + $from, $dayStart + 1440 + $to];

                if ($day === 7) {
                    $intervals[] = [0, $to];
                }
            }
        }

        return $intervals;
    }

    /**
     * The parts of the week outside these intervals, which do not overlap.
     *
     * @param  list<array{int, int}>  $intervals
     * @return list<array{int, int}>
     */
    private static function restOfWeek(array $intervals): array
    {
        sort($intervals);
        $rest = [];
        $covered = 0;

        foreach ($intervals as [$start, $end]) {
            if ($start > $covered) {
                $rest[] = [$covered, $start];
            }

            $covered = $end;
        }

        if ($covered < 7 * 1440) {
            $rest[] = [$covered, 7 * 1440];
        }

        return $rest;
    }

    /**
     * What a schedule does on holidays: those following the working hours
     * always count holidays as outside them.
     *
     * @param  array<string, mixed>  $schedule
     */
    private static function holidayRule(array $schedule): ?string
    {
        return match ($schedule['hours'] ?? null) {
            'during' => 'exclude',
            'outside' => 'include',
            default => $schedule['holidays'] ?? null,
        };
    }

    public static function minutes(mixed $time): ?int
    {
        if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $parts) !== 1) {
            return null;
        }

        return (int) $parts[1] * 60 + (int) $parts[2];
    }
}
