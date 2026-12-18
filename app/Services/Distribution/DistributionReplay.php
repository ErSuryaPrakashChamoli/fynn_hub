<?php

namespace App\Services\Distribution;

use App\Enums\DistributionStrategy;
use App\Models\DistributionDecision;
use App\Models\DistributionPolicy;
use App\Models\DistributionPolicyVersion;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Services\Distribution\Factors\PerformanceHistory;
use App\Services\Distribution\Strategies\FcfsStrategy;
use App\Services\Distribution\Strategies\WeightedStrategy;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Runs past leads through a policy version as if it had been active, and
 * compares that with what happened. A lead is replayed when it was routed
 * (it has a distribution decision) and was received in the period.
 *
 * The version takes a lead when its conditions match at the moment the
 * lead was received and no other active policy comes before it (lower
 * priority number, or equal priority and older) and matches. For first
 * come first served and the weighted draw, the employee is chosen from the
 * list the LMS gave at the lead's first decision that kept one, with the
 * capacity it reported then (not as the replay's own choices would have
 * changed it); the weighted draw uses performance over the look-back up
 * to the start of the lead's day and ramp-up on the day itself, and its
 * draws come from a seeded sequence, so the same seed gives the same
 * result. Nothing is saved and the LMS is not asked.
 */
class DistributionReplay
{
    /**
     * Most leads one replay reads; later ones are left out.
     */
    public const int MaxLeads = 2000;

    /**
     * Most leads listed one by one where the replay differs.
     */
    public const int MaxChanges = 50;

    public function __construct(
        private PolicyResolver $resolver,
        private FcfsStrategy $fcfs,
        private WeightedStrategy $weighted,
    ) {}

    /**
     * @return array{from: string, until: string, seed: int, strategy: string, fallback: string, leads: int, capped: bool, taken: int, released: int, taken_from: list<array{label: string, leads: int}>, results: array{same: int, different: int, nobody_free: int, pool: int, lms: int, no_list: int}, employees: list<array{lms_employee_id: string, name: string, actual: int, replay: int}>, changes: list<array{reference: string, received_at: string, actual: string, replay: string}>}
     */
    public function replay(DistributionPolicyVersion $version, CarbonImmutable $from, CarbonImmutable $until, int $seed = 1): array
    {
        $timezone = TenantContext::timezone();
        $policy = $version->policy;
        $rivals = $this->rivals($policy);
        $rivalsBefore = $rivals->filter(fn (DistributionPolicy $rival): bool => [$rival->priority, $rival->getKey()] < [$policy->priority, $policy->getKey()]);
        $random = new SeededRandomSource($seed);
        $fallback = $version->fallback_strategy ?? DistributionStrategy::LmsDirect;

        $leads = Lead::query()
            ->whereHas('distributionDecisions')
            ->whereBetween('received_at', [
                CarbonImmutable::parse($from->toDateString(), $timezone)->startOfDay()->utc(),
                CarbonImmutable::parse($until->toDateString(), $timezone)->endOfDay()->utc(),
            ])
            ->with([
                'source:id,code',
                'lmsState:id,lead_id,assignee_lms_id,assignee_name',
                'distributionDecisions' => fn ($query) => $query->orderBy('id')->with('policy:id,name'),
            ])
            ->orderBy('received_at')
            ->orderBy('id')
            ->limit(self::MaxLeads + 1)
            ->get();

        $result = [
            'from' => $from->toDateString(),
            'until' => $until->toDateString(),
            'seed' => $seed,
            'strategy' => $version->strategy->getLabel(),
            'fallback' => $fallback->getLabel(),
            'leads' => min($leads->count(), self::MaxLeads),
            'capped' => $leads->count() > self::MaxLeads,
            'taken' => 0,
            'released' => 0,
            'taken_from' => [],
            'results' => ['same' => 0, 'different' => 0, 'nobody_free' => 0, 'pool' => 0, 'lms' => 0, 'no_list' => 0],
            'employees' => [],
            'changes' => [],
        ];
        $takenFrom = [];
        $employees = [];
        $histories = [];

        foreach ($leads->take(self::MaxLeads) as $lead) {
            /** @var Lead $lead */
            $first = $lead->distributionDecisions->first();
            $at = CarbonImmutable::instance($lead->received_at);
            $actualId = $lead->lmsState?->assignee_lms_id;
            $actual = ($first?->policy?->name ?? 'No policy').' → '.($lead->lmsState?->assignee_name ?? $actualId ?? 'not assigned');
            $matches = $this->resolver->matches((array) $version->conditions, $lead, $at);
            $before = $matches ? $this->firstMatching($rivalsBefore, $lead, $at) : null;

            if (! $matches || $before !== null) {
                if ($first !== null && (int) $first->distribution_policy_id === (int) $policy->getKey()) {
                    $result['released']++;
                    $goesTo = $before ?? $this->firstMatching($rivals, $lead, $at);
                    $this->listChange($result, $lead, $at, $actual, $goesTo === null ? 'No policy: the LMS\'s own rules' : 'Goes to '.$goesTo->name);
                }

                continue;
            }

            $result['taken']++;
            $label = $first?->policy?->name ?? 'No policy: the LMS\'s own rules';
            $takenFrom[$label] = ($takenFrom[$label] ?? 0) + 1;

            if ($actualId !== null) {
                $employeeKey = LmsEmployee::key($lead->lms_scope, (string) $actualId);
                $employees[$employeeKey] ??= ['lms_employee_id' => (string) $actualId, 'name' => (string) ($lead->lmsState->assignee_name ?? $actualId), 'actual' => 0, 'replay' => 0];
                $employees[$employeeKey]['actual']++;
            }

            [$outcome, $chosen] = $this->choose($version, $lead, $at, $random, $histories);
            $result['results'][$outcome]++;

            if ($chosen !== null) {
                $employeeKey = LmsEmployee::key($lead->lms_scope, $chosen->lmsEmployeeId);
                $employees[$employeeKey] ??= ['lms_employee_id' => $chosen->lmsEmployeeId, 'name' => $chosen->name, 'actual' => 0, 'replay' => 0];
                $employees[$employeeKey]['replay']++;
            }

            $handledAlike = match ($outcome) {
                'same', 'no_list' => true,
                'pool' => $first?->strategy === $version->strategy,
                'lms' => $first?->strategy === DistributionStrategy::LmsDirect,
                default => false,
            };

            if (! $handledAlike) {
                $this->listChange($result, $lead, $at, $actual, match ($outcome) {
                    'different' => (string) $chosen?->name,
                    'nobody_free' => 'Nobody free, so: '.$fallback->getLabel(),
                    'pool' => 'Published to the pool',
                    default => 'Left to the LMS',
                });
            }
        }

        arsort($takenFrom);
        $result['taken_from'] = array_map(fn (string $label, int $count): array => ['label' => $label, 'leads' => $count], array_keys($takenFrom), array_values($takenFrom));
        $result['employees'] = collect($employees)
            ->sortBy([fn (array $a, array $b): int => ($b['actual'] + $b['replay']) <=> ($a['actual'] + $a['replay']), fn (array $a, array $b): int => $a['lms_employee_id'] <=> $b['lms_employee_id']])
            ->values()
            ->all();

        return $result;
    }

    /**
     * The organization's other active policies, in the order the resolver
     * tries them, with their current versions.
     *
     * @return Collection<int, DistributionPolicy>
     */
    private function rivals(DistributionPolicy $policy): Collection
    {
        return DistributionPolicy::query()
            ->where('is_active', true)
            ->where('current_version', '>', 0)
            ->whereKeyNot($policy->getKey())
            ->with('currentVersion')
            ->orderBy('priority')
            ->orderBy('id')
            ->get();
    }

    /**
     * The first of these policies whose current version matches the lead.
     *
     * @param  Collection<int, DistributionPolicy>  $policies
     */
    private function firstMatching(Collection $policies, Lead $lead, CarbonImmutable $at): ?DistributionPolicy
    {
        return $policies->first(fn (DistributionPolicy $policy): bool => $policy->currentVersion !== null
            && $this->resolver->matches((array) $policy->currentVersion->conditions, $lead, $at));
    }

    /**
     * What the version's strategy does with the lead, and whom it chooses.
     *
     * @param  array<string, PerformanceHistory>  $histories  by whose LMS and the organization's day, filled as needed
     * @return array{0: 'same'|'different'|'nobody_free'|'pool'|'lms'|'no_list', 1: ?AssignmentCandidate}
     */
    private function choose(DistributionPolicyVersion $version, Lead $lead, CarbonImmutable $at, SeededRandomSource $random, array &$histories): array
    {
        if ($version->strategy->isPool()) {
            return ['pool', null];
        }

        if (! $version->strategy->choosesEmployee()) {
            return ['lms', null];
        }

        $listed = $lead->distributionDecisions->first(fn (DistributionDecision $decision): bool => is_array($decision->candidates) && $decision->candidates !== []);
        $candidates = array_values(array_filter(array_map(
            fn (mixed $row): ?AssignmentCandidate => is_array($row) ? AssignmentCandidate::fromArray($row) : null,
            (array) $listed?->candidates,
        )));
        $context = new RoutingContext($lead, $version);
        $teams = $context->teams();

        if ($candidates === [] || ($teams !== [] && array_filter($candidates, fn (AssignmentCandidate $candidate): bool => $candidate->team !== null) === [])) {
            return ['no_list', null];
        }

        if ($teams !== []) {
            $candidates = array_values(array_filter($candidates, fn (AssignmentCandidate $candidate): bool => $candidate->inTeam($teams)));
        }

        if ($version->strategy === DistributionStrategy::Fcfs) {
            $chosen = $this->fcfs->choose($candidates, $context);
        } else {
            $dayStart = $at->setTimezone(TenantContext::timezone())->startOfDay();
            $history = $histories[$lead->lms_scope.':'.$dayStart->toDateString()] ??= PerformanceHistory::load((int) $version->setting('lookback_days', 90), (int) $version->setting('minimum_sample', 5), $dayStart, $lead->lms_scope);
            $ranking = $this->weighted->rank($candidates, $context, $history, $at);
            $chosen = $ranking['eligible'] === [] ? null : WeightedStrategy::draw($ranking['eligible'], $ranking['scores'], $random->fraction() * 100);
        }

        if ($chosen === null) {
            return ['nobody_free', null];
        }

        return [$chosen->lmsEmployeeId === (string) $lead->lmsState?->assignee_lms_id ? 'same' : 'different', $chosen];
    }

    /**
     * Lists a lead the replay routes differently, up to MaxChanges.
     *
     * @param  array{changes: list<array{reference: string, received_at: string, actual: string, replay: string}>}  $result
     */
    private function listChange(array &$result, Lead $lead, CarbonImmutable $at, string $actual, string $replay): void
    {
        if (count($result['changes']) >= self::MaxChanges) {
            return;
        }

        $result['changes'][] = [
            'reference' => (string) $lead->reference,
            'received_at' => $at->setTimezone(TenantContext::timezone())->format('j M Y, H:i'),
            'actual' => $actual,
            'replay' => $replay,
        ];
    }
}
