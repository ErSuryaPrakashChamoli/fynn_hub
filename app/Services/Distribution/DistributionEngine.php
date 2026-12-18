<?php

namespace App\Services\Distribution;

use App\Enums\AlertSeverity;
use App\Enums\AssignmentStatus;
use App\Enums\DecisionOutcome;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\DistributionStatus;
use App\Enums\DistributionStrategy;
use App\Enums\Integration;
use App\Enums\PoolEntryStatus;
use App\Enums\StatusHistoryKind;
use App\Models\DistributionDecision;
use App\Models\DistributionPolicyVersion;
use App\Models\Lead;
use App\Models\LeadPoolEntry;
use App\Models\LmsEmployee;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Leads\LeadTimeline;
use App\Services\Lms\LmsStateUpdater;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\OutboundDispatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Routes eligible leads by the organization's distribution policies:
 *
 * 1. the first matching active policy (else "let the LMS assign");
 * 2. its strategy requests an employee, publishes to a pool, or leaves the
 *    lead to the LMS;
 * 3. when a strategy cannot route (no assignment API, nobody with
 *    capacity, pool expired, LMS refusal), the fallback runs, and finally
 *    the LMS assigns by its own rules.
 *
 * Every step is a DistributionDecision. An assignment counts only when the
 * LMS confirms it (in its answer or by a lead.assigned event); FLI never
 * assigns on its own.
 */
class DistributionEngine
{
    /**
     * Hard limit of routing steps per lead, whatever the policy says.
     */
    public const int MaxSteps = 12;

    public function __construct(
        private PolicyResolver $policies,
        private StrategyRegistry $strategies,
        private LeadTimeline $timeline,
        private LmsStateUpdater $lmsState,
        private AlertManager $alerts,
        private OutboundDispatcher $dispatcher,
        private AuditLogger $audit,
    ) {}

    /**
     * Decides how a newly eligible lead is assigned, before it is queued
     * for the LMS: the lead.create payload carries the decision. Whose LMS
     * the lead is routed for is kept with it, as the employees named are
     * that LMS's.
     */
    public function route(Lead $lead): DistributionDecision
    {
        $lead->forceFill(['lms_scope' => $lead->currentLmsScope()])->save();

        $version = $this->policies->resolve($lead);

        return $this->decide($lead, $version, $version?->strategy ?? DistributionStrategy::LmsDirect, [], afterDelivery: false);
    }

    /**
     * The LMS answered an assignment request: in its lead.create response
     * (`assignment` block) or a lead.assign response.
     *
     * @param  array<string, mixed>|null  $answer  `status` assigned|rejected, `assignee` {lms_employee_id, name}, `reason_code`, `message`
     */
    public function assignmentAnswered(DistributionDecision $decision, ?array $answer): void
    {
        if ($answer === null || ! $decision->outcome->isOpen()) {
            return;
        }

        $lead = $decision->lead;

        if (($answer['status'] ?? null) === 'assigned') {
            $this->confirm($decision, (string) data_get($answer, 'assignee.lms_employee_id', $decision->requested_lms_employee_id), data_get($answer, 'assignee.name'));

            return;
        }

        if (($answer['status'] ?? null) !== 'rejected') {
            return;
        }

        $reason = trim(($answer['reason_code'] ?? 'refused').': '.($answer['message'] ?? ''), ': ');

        $decision->forceFill(['outcome' => DecisionOutcome::Rejected, 'reason' => Str::limit($reason, 250), 'resolved_at' => now()])->save();
        $decision->poolEntry?->forceFill(['closed_at' => now()])->save();

        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'The LMS refused '.($decision->requested_employee_name ?? 'the assignment'), null, AssignmentStatus::Requested->value, $reason);

        if ($decision->requested_lms_employee_id === null) {
            $this->giveUp($lead, 'The LMS could not assign the lead by its own rules: '.$reason);

            return;
        }

        if ($decision->strategy === DistributionStrategy::Manual) {
            $this->giveUp($lead, 'The LMS refused the manual request for '.($decision->requested_employee_name ?? $decision->requested_lms_employee_id).': '.$reason);

            return;
        }

        $version = $decision->policyVersion;
        $excluded = $lead->distributionDecisions()->where('outcome', DecisionOutcome::Rejected)->whereNotNull('requested_lms_employee_id')->pluck('requested_lms_employee_id')->all();
        $sameStrategyAttempts = $lead->distributionDecisions()->where('strategy', $decision->strategy)->whereIn('outcome', [DecisionOutcome::Rejected])->count();

        $next = $decision->strategy->choosesEmployee() && $sameStrategyAttempts < (int) ($version?->setting('max_attempts', 3) ?? 3)
            ? $decision->strategy
            : $this->nextStrategy($version, [$decision->strategy]);

        $this->decide($lead, $version, $next ?? DistributionStrategy::LmsDirect, $excluded, afterDelivery: true);
    }

    /**
     * The lead.create delivery succeeded. The LMS's answer to the routing it
     * carried is applied; if the routing changed while the lead was on its
     * way (a pool closed, a fallback ran), the LMS is told now.
     *
     * @param  array<string, mixed>  $sent  the payload's `assignment` block
     * @param  array<string, mixed>|null  $answer  the response's `assignment` block
     */
    public function leadDelivered(Lead $lead, array $sent, ?array $answer): void
    {
        $sentDecision = filled($sent['decision_id'] ?? null) ? $lead->distributionDecisions()->find($sent['decision_id']) : null;

        if ($sentDecision !== null && $answer !== null) {
            $this->assignmentAnswered($sentDecision, $answer);
        }

        $latest = $lead->distributionDecisions()->latest('id')->first();

        if ($latest === null || $latest->is($sentDecision)) {
            return;
        }

        if ($latest->outcome === DecisionOutcome::LeftToLms && ($sent['mode'] ?? 'lms') !== 'lms') {
            $latest->forceFill(['outcome' => DecisionOutcome::Requested, 'reason' => 'The LMS is asked to assign by its own rules.'])->save();
            $this->setStatus($lead, AssignmentStatus::Requested);
        }

        if ($latest->outcome === DecisionOutcome::Requested) {
            $this->requestAssignment($latest);
        }
    }

    /**
     * An assignment request could not reach the LMS within the retry
     * window: the lead needs a person.
     */
    public function assignmentUndeliverable(DistributionDecision $decision, string $error): void
    {
        if (! $decision->outcome->isOpen()) {
            return;
        }

        $decision->forceFill(['outcome' => DecisionOutcome::Rejected, 'reason' => Str::limit('Not delivered: '.$error, 250), 'resolved_at' => now()])->save();

        $this->giveUp($decision->lead, 'The assignment request could not reach the LMS: '.$error);
    }

    /**
     * The LMS reported an assignment by event. It is the authority: an open
     * request is confirmed, or marked overridden when the LMS chose someone
     * else.
     */
    public function assignmentReported(Lead $lead, string $lmsEmployeeId, ?string $name): void
    {
        $open = $lead->distributionDecisions()
            ->whereIn('outcome', [DecisionOutcome::Requested, DecisionOutcome::Claimed, DecisionOutcome::Pooled, DecisionOutcome::LeftToLms])
            ->latest('id')
            ->first();

        if ($open !== null) {
            $this->confirm($open, $lmsEmployeeId, $name, recordTimeline: false);

            return;
        }

        if ($lead->assignment_status !== AssignmentStatus::Confirmed) {
            $lead->forceFill(['assignment_status' => AssignmentStatus::Confirmed])->save();
        }
    }

    /**
     * A member asks the LMS to assign the lead to an employee, or by its own
     * rules when none is named: for leads that need attention, were left to
     * the LMS, or should move to someone else. The request overrides the
     * policy, so it needs a reason, kept with the decision, on the timeline
     * and in the audit log. The LMS still decides; a refusal flags the lead
     * again.
     *
     * @throws ValidationException when no reason is given, the LMS does not hold the lead yet or a request is still open
     */
    public function requestManually(Lead $lead, ?string $lmsEmployeeId, ?string $employeeName, User $actor, string $reason): DistributionDecision
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give the reason for overriding the distribution policy.']);
        }

        if (! $this->isInLms($lead)) {
            throw ValidationException::withMessages(['lms_employee_id' => 'The lead must reach the LMS before it can be assigned.']);
        }

        if (in_array($lead->assignment_status, [AssignmentStatus::Requested, AssignmentStatus::Claimed, AssignmentStatus::Pooled], true)) {
            throw ValidationException::withMessages(['lms_employee_id' => 'An assignment is already in progress for this lead.']);
        }

        return DB::transaction(function () use ($lead, $lmsEmployeeId, $employeeName, $actor, $reason): DistributionDecision {
            $decision = $this->record($lead, null, DistributionStrategy::Manual, $lead->distributionDecisions()->count() + 1, DecisionOutcome::Requested, [
                'requested_lms_employee_id' => $lmsEmployeeId,
                'requested_employee_name' => $employeeName === null ? null : Str::limit($employeeName, 250, ''),
                'reason' => Str::limit('Requested by '.$actor->name.': '.$reason, 250),
            ]);

            $this->setStatus($lead, AssignmentStatus::Requested);
            $this->timeline->record($lead, StatusHistoryKind::Distribution, $lmsEmployeeId === null ? 'The LMS is asked to assign the lead' : 'Assignment to '.($employeeName ?? $lmsEmployeeId).' requested', null, AssignmentStatus::Requested->value, 'Manual request by '.$actor->name.': '.$reason.' Waiting for the LMS to confirm.');
            $this->audit->log('distribution.manual_request', "Assignment of lead {$lead->reference} requested manually", $lead, ['lms_employee_id' => $lmsEmployeeId, 'decision_id' => $decision->getKey(), 'reason' => $reason], $actor);
            $this->requestAssignment($decision);

            return $decision;
        });
    }

    /**
     * Pool entries whose claim window has ended go to the fallback strategy.
     * Runs for the current organization.
     */
    public function expirePools(int $limit = 200): int
    {
        $expired = 0;

        $entries = LeadPoolEntry::query()
            ->where('status', PoolEntryStatus::Open)
            ->where('expires_at', '<=', now())
            ->with(['decision.policyVersion', 'lead'])
            ->orderBy('expires_at')
            ->limit($limit)
            ->get();

        foreach ($entries as $entry) {
            $closed = LeadPoolEntry::query()
                ->whereKey($entry->getKey())
                ->where('status', PoolEntryStatus::Open)
                ->update(['status' => PoolEntryStatus::Expired, 'closed_at' => now(), 'updated_at' => now()]);

            if ($closed !== 1 || $entry->lead === null) {
                continue;
            }

            $expired++;
            $decision = $entry->decision;

            DB::transaction(function () use ($entry, $decision): void {
                $decision?->forceFill(['outcome' => DecisionOutcome::Expired, 'reason' => 'Nobody claimed the lead in time.', 'resolved_at' => now()])->save();

                $this->timeline->record($entry->lead, StatusHistoryKind::Distribution, 'Nobody claimed the lead from the pool', AssignmentStatus::Pooled->value, null);

                $next = $this->nextStrategy($decision?->policyVersion, [$decision?->strategy ?? DistributionStrategy::OpenPool, DistributionStrategy::OpenPool, DistributionStrategy::OddHourPool]);

                $this->decide($entry->lead, $decision?->policyVersion, $next ?? DistributionStrategy::LmsDirect, [], afterDelivery: $this->isInLms($entry->lead));
            });
        }

        return $expired;
    }

    /**
     * Asks the LMS to assign the lead as the decision says (contract L7),
     * through the outbox.
     */
    public function requestAssignment(DistributionDecision $decision): OutboundDelivery
    {
        $lead = $decision->lead;

        $delivery = OutboundDelivery::query()->firstOrCreate(
            ['idempotency_key' => 'fynnhub:'.$lead->central_lead_id.':assign:'.$decision->getKey()],
            [
                'target' => DeliveryTarget::Lms,
                'lead_id' => $lead->getKey(),
                'event' => 'lead.assign',
                'payload' => [
                    'central_lead_id' => $lead->central_lead_id,
                    'mode' => $decision->requested_lms_employee_id === null ? 'auto' : 'requested',
                    'lms_employee_id' => $decision->requested_lms_employee_id,
                    'decision_id' => (string) $decision->getKey(),
                    'strategy' => $decision->strategy->value,
                ],
                'status' => DeliveryStatus::Pending,
            ],
        );

        if ($delivery->wasRecentlyCreated) {
            DB::afterCommit(fn () => $this->dispatcher->dispatch($delivery));
        }

        return $delivery;
    }

    /**
     * Runs a strategy and records the result; follows the fallback chain
     * when the strategy cannot route.
     *
     * @param  list<string>  $excluded
     * @param  list<DistributionStrategy>  $tried
     */
    private function decide(Lead $lead, ?DistributionPolicyVersion $version, DistributionStrategy $strategy, array $excluded, bool $afterDelivery, array $tried = []): DistributionDecision
    {
        $steps = $lead->distributionDecisions()->count();

        if ($steps >= self::MaxSteps) {
            return $this->giveUp($lead, 'Too many routing attempts.');
        }

        $result = $this->strategies->for($strategy)->decide(new RoutingContext($lead, $version, $excluded, $steps + 1));
        $tried[] = $strategy;

        return match ($result->kind) {
            StrategyResult::Assign => $this->requestEmployee($lead, $version, $strategy, $result, $afterDelivery, $steps + 1),
            StrategyResult::Pool => $this->publishToPool($lead, $version, $strategy, $result, $steps + 1),
            StrategyResult::LeaveToLms => $this->leaveToLms($lead, $version, $strategy, $afterDelivery, $steps + 1, $result->reason),
            default => $this->fallBack($lead, $version, $strategy, $result, $excluded, $afterDelivery, $tried, $steps + 1),
        };
    }

    private function requestEmployee(Lead $lead, ?DistributionPolicyVersion $version, DistributionStrategy $strategy, StrategyResult $result, bool $afterDelivery, int $attempt): DistributionDecision
    {
        $candidate = $result->candidate;
        $decision = $this->record($lead, $version, $strategy, $attempt, DecisionOutcome::Requested, [
            'requested_lms_employee_id' => $candidate?->lmsEmployeeId,
            'requested_employee_name' => $candidate?->name,
            'probability' => $result->probability,
            'candidates' => $result->candidates,
            'reason' => $result->reason,
        ]);

        $this->setStatus($lead, AssignmentStatus::Requested);
        $this->timeline->record(
            $lead,
            StatusHistoryKind::Distribution,
            'Assignment to '.$candidate?->name.' requested',
            null,
            AssignmentStatus::Requested->value,
            $strategy->getLabel().($result->probability === null ? '' : ', chance '.round($result->probability, 1).'%').'. Waiting for the LMS to confirm.',
        );

        if ($afterDelivery) {
            $this->requestAssignment($decision);
        }

        return $decision;
    }

    private function publishToPool(Lead $lead, ?DistributionPolicyVersion $version, DistributionStrategy $strategy, StrategyResult $result, int $attempt): DistributionDecision
    {
        $decision = $this->record($lead, $version, $strategy, $attempt, DecisionOutcome::Pooled, ['reason' => 'Open for claims until '.$result->expiresAt?->toIso8601String()]);

        LeadPoolEntry::query()->create([
            'lead_id' => $lead->getKey(),
            'distribution_decision_id' => $decision->getKey(),
            'pool' => (string) $result->pool,
            'status' => PoolEntryStatus::Open,
            'opened_at' => now(),
            'expires_at' => $result->expiresAt,
        ]);

        $this->setStatus($lead, AssignmentStatus::Pooled);
        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Published to the '.str_replace('_', '-', (string) $result->pool).' pool', null, AssignmentStatus::Pooled->value, 'Open for claims until '.$result->expiresAt?->setTimezone($this->timezone())->format('d M H:i'));

        return $decision;
    }

    private function leaveToLms(Lead $lead, ?DistributionPolicyVersion $version, DistributionStrategy $strategy, bool $afterDelivery, int $attempt, ?string $reason): DistributionDecision
    {
        if (! $afterDelivery) {
            $decision = $this->record($lead, $version, $strategy, $attempt, DecisionOutcome::LeftToLms, ['reason' => $reason]);
            $this->setStatus($lead, AssignmentStatus::LeftToLms);

            return $decision;
        }

        $decision = $this->record($lead, $version, $strategy, $attempt, DecisionOutcome::Requested, ['reason' => 'The LMS is asked to assign by its own rules.']);
        $this->setStatus($lead, AssignmentStatus::Requested);
        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'The LMS is asked to assign the lead', null, AssignmentStatus::Requested->value);
        $this->requestAssignment($decision);

        return $decision;
    }

    /**
     * @param  list<string>  $excluded
     * @param  list<DistributionStrategy>  $tried
     */
    private function fallBack(Lead $lead, ?DistributionPolicyVersion $version, DistributionStrategy $strategy, StrategyResult $result, array $excluded, bool $afterDelivery, array $tried, int $attempt): DistributionDecision
    {
        $this->record($lead, $version, $strategy, $attempt, $result->kind === StrategyResult::Unavailable ? DecisionOutcome::Unavailable : DecisionOutcome::NoCandidate, [
            'reason' => $result->reason,
            'candidates' => $result->candidates === [] ? null : $result->candidates,
            'resolved_at' => now(),
        ]);

        $this->timeline->record($lead, StatusHistoryKind::Distribution, $strategy->getLabel().' could not route the lead', null, null, $result->reason);

        $next = $this->nextStrategy($version, $tried) ?? DistributionStrategy::LmsDirect;

        return $this->decide($lead, $version, $next, $excluded, $afterDelivery, $tried);
    }

    /**
     * @param  list<DistributionStrategy|null>  $tried
     */
    private function nextStrategy(?DistributionPolicyVersion $version, array $tried): ?DistributionStrategy
    {
        foreach ([$version?->fallback_strategy, DistributionStrategy::LmsDirect] as $candidate) {
            if ($candidate !== null && ! in_array($candidate, $tried, true)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  bool  $recordTimeline  false when an LMS event already writes the timeline entry
     */
    private function confirm(DistributionDecision $decision, string $lmsEmployeeId, ?string $name, bool $recordTimeline = true): void
    {
        $lead = $decision->lead;
        $expected = $decision->requested_lms_employee_id;
        $outcome = $expected === null || $expected === $lmsEmployeeId ? DecisionOutcome::Confirmed : DecisionOutcome::Overridden;
        $name ??= $expected === $lmsEmployeeId ? $decision->requested_employee_name : null;

        $decision->forceFill(['outcome' => $outcome, 'confirmed_lms_employee_id' => $lmsEmployeeId, 'resolved_at' => now()])->save();

        $entry = $decision->poolEntry;

        if ($entry !== null && $entry->status === PoolEntryStatus::Open) {
            $entry->forceFill(['status' => PoolEntryStatus::Withdrawn, 'closed_at' => now()])->save();
        } else {
            $entry?->forceFill(['closed_at' => now()])->save();
        }

        if (filled($name)) {
            LmsEmployee::query()->updateOrCreate(['lms_scope' => $lead->currentLmsScope(), 'lms_employee_id' => $lmsEmployeeId], ['name' => Str::limit((string) $name, 250, ''), 'last_seen_at' => now()]);
        }

        $this->lmsState->state($lead)->fill(['assignee_lms_id' => $lmsEmployeeId, 'assignee_name' => $name ?? $this->lmsState->state($lead)->assignee_name])->save();
        $this->setStatus($lead, AssignmentStatus::Confirmed);

        if (! $recordTimeline) {
            return;
        }

        $this->timeline->record(
            $lead,
            StatusHistoryKind::Distribution,
            'Assigned to '.($name ?? $lmsEmployeeId),
            null,
            AssignmentStatus::Confirmed->value,
            $outcome === DecisionOutcome::Overridden ? 'Confirmed by the LMS, which chose a different employee than requested.' : 'Confirmed by the LMS.',
        );
    }

    private function giveUp(Lead $lead, string $reason): DistributionDecision
    {
        $this->setStatus($lead, AssignmentStatus::Unassigned);
        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Assignment needs attention', null, AssignmentStatus::Unassigned->value, $reason);
        $this->alerts->raise('distribution.unassigned', AlertSeverity::Warning, 'Leads could not be assigned', $reason, Integration::Lms, ['lead' => $lead->reference]);

        return $lead->distributionDecisions()->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function record(Lead $lead, ?DistributionPolicyVersion $version, DistributionStrategy $strategy, int $attempt, DecisionOutcome $outcome, array $attributes = []): DistributionDecision
    {
        return DistributionDecision::query()->create([
            'lead_id' => $lead->getKey(),
            'distribution_policy_id' => $version?->distribution_policy_id,
            'distribution_policy_version_id' => $version?->getKey(),
            'attempt' => $attempt,
            'strategy' => $strategy,
            'outcome' => $outcome,
            'decided_at' => now(),
            ...$attributes,
        ]);
    }

    private function setStatus(Lead $lead, AssignmentStatus $status): void
    {
        $lead->forceFill(['assignment_status' => $status])->save();
    }

    private function isInLms(Lead $lead): bool
    {
        return in_array($lead->distribution_status, [DistributionStatus::Delivered, DistributionStatus::DuplicateInLms], true);
    }

    private function timezone(): string
    {
        return TenantContext::organization()?->timezone ?? (string) config('app.timezone');
    }
}
