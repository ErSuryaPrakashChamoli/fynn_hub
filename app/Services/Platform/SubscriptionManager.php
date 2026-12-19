<?php

namespace App\Services\Platform;

use App\Enums\AlertSeverity;
use App\Enums\BillingInterval;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Enums\SuspensionReason;
use App\Enums\UserRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SubscriptionNotice;
use App\Services\Audit\AuditLogger;
use App\Services\Monitoring\AlertManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * The life of an organization's subscription: trial, active, past due,
 * grace, cancelled. FLI owns this state (AD-19); a payment provider only
 * tells it that a period was paid for. Every change is made here, under a
 * lock on the subscription, and audited.
 *
 * A plan is taken only while the organization fits its limits. A smaller
 * plan starts when the paid period renews.
 */
class SubscriptionManager
{
    public function __construct(
        private Entitlements $entitlements,
        private AuditLogger $audit,
        private AlertManager $alerts,
    ) {}

    /**
     * The organization's subscription, started when it has none yet.
     */
    public function for(Organization $organization): Subscription
    {
        return Subscription::query()->firstOrCreate(['organization_id' => $organization->getKey()], [
            'status' => $organization->plan === Plan::Trial ? SubscriptionStatus::Trialing : SubscriptionStatus::Active,
            'status_since' => now(),
        ]);
    }

    /**
     * Put the organization on a paid plan from now: the first payment, a
     * larger plan, or a return after it ended. Without an interval the
     * platform manages it and it never lapses.
     */
    public function activate(Organization $organization, Plan $plan, ?BillingInterval $interval, ?User $by = null): Subscription
    {
        if ($plan === Plan::Trial) {
            $this->refuse('A trial is not a paid plan.');
        }

        return $this->change($organization, $by, function (Organization $organization, Subscription $subscription) use ($plan, $interval): array {
            $this->refuseUnlessFits($organization, $plan);

            $start = CarbonImmutable::now();
            $from = $organization->plan;
            $liftsSuspension = $organization->suspension_reason === SuspensionReason::Subscription;

            $organization->forceFill(['plan' => $plan, 'trial_ends_at' => null, ...$liftsSuspension ? ['status' => OrganizationStatus::Active, 'suspended_at' => null, 'suspension_reason' => null] : []])->save();

            $subscription->fill([
                'status' => SubscriptionStatus::Active,
                'status_since' => $start,
                'billing_interval' => $interval,
                'current_period_start' => $start,
                'current_period_end' => $interval?->after($start),
                ...self::nothingPlanned(),
            ]);

            TenantContext::run(null, function () use ($organization, $plan): void {
                $this->alerts->resolve(self::planRequestKey($organization), "On the {$plan->getLabel()} plan.");
                $this->alerts->resolve('subscription.plan_refused.'.$organization->getKey(), "On the {$plan->getLabel()} plan.");
            });

            return ['subscription.activated', "Subscription active on the {$plan->getLabel()} plan", ['from_plan' => $from->value, 'to_plan' => $plan->value]];
        });
    }

    /**
     * The next period was paid for. It follows the last one without a gap,
     * also when the payment came late, and takes the planned smaller plan,
     * or the plan and the interval that were paid for.
     */
    public function renew(Organization $organization, ?User $by = null, ?Plan $plan = null, ?BillingInterval $interval = null): Subscription
    {
        return $this->change($organization, $by, function (Organization $organization, Subscription $subscription) use ($plan, $interval): array {
            if (! $this->isRenewable($subscription)) {
                $this->refuse('There is no paid period to renew. Choose a plan instead.');
            }

            if ($subscription->cancel_at_period_end) {
                $this->refuse('This subscription is set to end. Resume it before renewing.');
            }

            $from = $organization->plan;
            $start = $subscription->current_period_end;
            $next = $plan ?? $subscription->next_plan;
            $next = $next === $from ? null : $next;
            $nextAt = $next === null ? null : ($next === $subscription->next_plan ? $subscription->next_plan_at : null) ?? $start;
            $isPlanLater = $nextAt?->isFuture() === true;
            $problems = $next === null || $isPlanLater ? [] : $this->entitlements->problemsWith($organization, $next);

            if ($next !== null && ! $isPlanLater && $problems === []) {
                $organization->forceFill(['plan' => $next])->save();
            }

            $interval ??= $subscription->billing_interval;

            $subscription->fill([
                'status' => SubscriptionStatus::Active,
                'status_since' => $subscription->status === SubscriptionStatus::Active ? $subscription->status_since : now(),
                'billing_interval' => $interval,
                'current_period_start' => $start,
                'current_period_end' => $interval->after($start),
                ...self::nothingPlanned(),
                // The larger plan is paid for until the new period begins.
                ...$isPlanLater ? ['next_plan' => $next, 'next_plan_at' => $nextAt] : [],
            ]);

            if ($problems !== []) {
                $this->keepLargerPlan($organization, $next, $problems);
            }

            return ['subscription.renewed', 'Subscription renewed until '.$subscription->current_period_end->toDateString(), ['from_plan' => $from->value, 'to_plan' => $organization->plan->value, 'plan_change_refused' => $problems]];
        });
    }

    /**
     * Whether a period was paid for that another one can follow.
     */
    public function isRenewable(Subscription $subscription): bool
    {
        return in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::Grace], true)
            && $subscription->billing_interval !== null
            && $subscription->current_period_end !== null;
    }

    /**
     * Take a smaller plan when the paid period renews.
     */
    public function scheduleDowngrade(Organization $organization, Plan $plan, ?User $by = null): Subscription
    {
        return $this->change($organization, $by, function (Organization $organization, Subscription $subscription) use ($plan): array {
            $this->refuseUnlessSelfService($subscription);
            $this->refuseWhenPaidPlanIsComing($subscription);

            if ($plan === Plan::Trial || ! $plan->isSmallerThan($organization->plan)) {
                $this->refuse('Choose a smaller plan than the current one.');
            }

            $this->refuseUnlessFits($organization, $plan);
            $subscription->fill(['next_plan' => $plan]);

            return ['subscription.downgrade_planned', "Change to the {$plan->getLabel()} plan planned for ".$subscription->current_period_end->toDateString(), ['from_plan' => $organization->plan->value, 'to_plan' => $plan->value]];
        });
    }

    public function keepPlan(Organization $organization, ?User $by = null): Subscription
    {
        return $this->change($organization, $by, function (Organization $organization, Subscription $subscription): array {
            if ($subscription->next_plan === null) {
                $this->refuse('No plan change is planned.');
            }

            $this->refuseWhenPaidPlanIsComing($subscription);

            $dropped = $subscription->next_plan;
            $subscription->fill(['next_plan' => null]);

            return ['subscription.downgrade_dropped', "Staying on the {$organization->plan->getLabel()} plan", ['dropped_plan' => $dropped->value]];
        });
    }

    /**
     * Stop at the end of what is paid for; nothing changes until then.
     */
    public function cancelAtPeriodEnd(Organization $organization, ?string $reason = null, ?User $by = null): Subscription
    {
        return $this->change($organization, $by, function (Organization $organization, Subscription $subscription) use ($reason): array {
            $this->refuseUnlessSelfService($subscription);

            if ($subscription->cancel_at_period_end) {
                $this->refuse('This subscription is already set to end.');
            }

            $subscription->fill(['cancel_at_period_end' => true, 'cancel_reason' => $reason, ...$subscription->next_plan_at === null ? ['next_plan' => null] : []]);

            return ['subscription.cancellation_planned', 'Subscription set to end on '.$subscription->current_period_end->toDateString(), ['reason' => $reason]];
        });
    }

    public function resume(Organization $organization, ?User $by = null): Subscription
    {
        return $this->change($organization, $by, function (Organization $organization, Subscription $subscription): array {
            if (! $subscription->cancel_at_period_end || $subscription->status === SubscriptionStatus::Cancelled) {
                $this->refuse('This subscription is not set to end.');
            }

            $subscription->fill(['cancel_at_period_end' => false, 'cancel_reason' => null]);

            return ['subscription.resumed', 'Subscription continues after '.$subscription->current_period_end?->toDateString(), []];
        });
    }

    public function extendTrial(Organization $organization, CarbonImmutable $until, ?User $by = null): Subscription
    {
        return $this->change($organization, $by, function (Organization $organization, Subscription $subscription) use ($until): array {
            $isTrial = $organization->plan === Plan::Trial && in_array($subscription->status, [SubscriptionStatus::Trialing, SubscriptionStatus::Grace], true);

            if (! $isTrial || $until->isPast()) {
                $this->refuse($isTrial ? 'Choose a later date.' : 'This organization is not on a trial.');
            }

            $organization->forceFill(['trial_ends_at' => $until])->save();
            $subscription->fill(['status' => SubscriptionStatus::Trialing, 'status_since' => $subscription->status === SubscriptionStatus::Trialing ? $subscription->status_since : now(), 'last_reminder' => null]);

            return ['subscription.trial_extended', 'Trial extended to '.$until->toDateString(), []];
        });
    }

    /**
     * End it now and suspend the organization. Its data is kept.
     */
    public function cancelNow(Organization $organization, ?string $reason = null, ?User $by = null): Subscription
    {
        $this->refuseForPlatformOrganization($organization);

        return $this->change($organization, $by, function (Organization $organization, Subscription $subscription) use ($reason): array {
            if ($subscription->status === SubscriptionStatus::Cancelled) {
                $this->refuse('This subscription has already ended.');
            }

            return $this->end($organization, $subscription, $reason);
        });
    }

    /**
     * Ask the platform for a plan that FLI cannot switch to by itself:
     * a larger one, or any change while nothing is being paid for.
     */
    public function requestPlan(Organization $organization, Plan $plan, User $by): void
    {
        if ($plan === Plan::Trial || ($plan === $organization->plan && $this->for($organization)->status === SubscriptionStatus::Active)) {
            $this->refuse('Choose another plan than the current one.');
        }

        $this->refuseUnlessFits($organization, $plan);
        $this->audit->log('subscription.plan_requested', "Asked for the {$plan->getLabel()} plan", $organization, ['organization_id' => $organization->getKey(), 'from_plan' => $organization->plan->value, 'to_plan' => $plan->value], $by);

        TenantContext::run(null, fn () => $this->alerts->raise(self::planRequestKey($organization), AlertSeverity::Warning, "{$organization->name} asks for the {$plan->getLabel()} plan", "{$by->name} asked to change from the {$organization->plan->getLabel()} plan. Set it under Administration, All organizations."));
    }

    /**
     * Suspend an organization by decision of the platform. Its subscription
     * stands still until it is reinstated.
     */
    public function suspend(Organization $organization, string $reason, User $by): void
    {
        $this->refuseForPlatformOrganization($organization);

        $this->change($organization, $by, function (Organization $organization) use ($reason): array {
            if (! $organization->isActive()) {
                $this->refuse('This organization is already suspended.');
            }

            $organization->forceFill(['status' => OrganizationStatus::Suspended, 'suspended_at' => now(), 'suspension_reason' => SuspensionReason::Platform])->save();

            return ['organization.suspended', 'Organization suspended by the platform', ['reason' => $reason]];
        });
    }

    public function reinstate(Organization $organization, User $by): void
    {
        $this->change($organization, $by, function (Organization $organization, Subscription $subscription): array {
            if ($organization->isActive()) {
                $this->refuse('This organization is not suspended.');
            }

            if ($subscription->status === SubscriptionStatus::Cancelled) {
                $this->refuse('Its subscription has ended. Put it on a plan instead.');
            }

            $organization->forceFill(['status' => OrganizationStatus::Active, 'suspended_at' => null, 'suspension_reason' => null])->save();

            return ['organization.reinstated', 'Organization reinstated', []];
        });
    }

    /**
     * Move the subscription on when its time has come, at most one step, so
     * the organization always gets the full notice of each stage.
     */
    public function advance(Organization $organization): Subscription
    {
        $subscription = $this->for($organization);

        if ($subscription->next_plan_at?->isPast() === true) {
            $subscription = $this->change($organization, null, fn (Organization $organization, Subscription $subscription): ?array => $subscription->next_plan_at?->isPast() === true ? $this->startPaidPlan($organization, $subscription) : null);
        }

        return $this->isDue($organization, $subscription)
            ? $this->change($organization, null, fn (Organization $organization, Subscription $subscription): ?array => $this->isDue($organization, $subscription) ? $this->step($organization, $subscription) : null)
            : $this->remind($organization, $subscription);
    }

    /**
     * When the trial, the paid period or the unpaid stage ends; null when
     * nothing is going to happen.
     */
    public function stageEnds(Organization $organization, Subscription $subscription): ?CarbonImmutable
    {
        return match ($subscription->status) {
            SubscriptionStatus::Trialing => $organization->trial_ends_at?->toImmutable(),
            SubscriptionStatus::Active => $subscription->current_period_end,
            SubscriptionStatus::PastDue => $subscription->status_since->addDays((int) config('fynnhub.subscriptions.past_due_days')),
            SubscriptionStatus::Grace => $subscription->status_since->addDays((int) config('fynnhub.subscriptions.grace_days')),
            SubscriptionStatus::Cancelled => null,
        };
    }

    /**
     * The period of a smaller plan that was paid for ahead begins.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function startPaidPlan(Organization $organization, Subscription $subscription): array
    {
        $from = $organization->plan;
        $next = $subscription->next_plan;
        $problems = $this->entitlements->problemsWith($organization, $next);
        $subscription->fill(['next_plan' => null, 'next_plan_at' => null]);

        if ($problems !== []) {
            $this->keepLargerPlan($organization, $next, $problems);
        } else {
            $organization->forceFill(['plan' => $next])->save();
        }

        return ['subscription.plan_started', "On the {$organization->plan->getLabel()} plan", ['from_plan' => $from->value, 'to_plan' => $organization->plan->value, 'plan_change_refused' => $problems]];
    }

    /**
     * The organization outgrew the smaller plan that was paid for. It loses
     * nothing: it stays on the larger one until it and the platform agree.
     *
     * @param  list<string>  $problems
     */
    private function keepLargerPlan(Organization $organization, Plan $refused, array $problems): void
    {
        $current = $organization->plan->getLabel();
        $this->tellOwners($organization, "Still on the {$current} plan", "The change to the {$refused->getLabel()} plan was not made at the renewal. ".implode(' ', $problems));

        TenantContext::run(null, fn () => $this->alerts->raise('subscription.plan_refused.'.$organization->getKey(), AlertSeverity::Warning, "{$organization->name} stays on the {$current} plan", "It renewed for the {$refused->getLabel()} plan, which it has outgrown. Agree on the plan with its owners, and set it under Administration, All organizations."));
    }

    private function isDue(Organization $organization, Subscription $subscription): bool
    {
        return $this->stageEnds($organization, $subscription)?->lte(now()) === true;
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function step(Organization $organization, Subscription $subscription): array
    {
        if ($subscription->status === SubscriptionStatus::Grace || ($subscription->status === SubscriptionStatus::Active && $subscription->cancel_at_period_end)) {
            return $this->end($organization, $subscription, $subscription->cancel_reason ?? 'Not paid for');
        }

        $wasTrial = $subscription->status === SubscriptionStatus::Trialing;
        $status = $subscription->status === SubscriptionStatus::Active ? SubscriptionStatus::PastDue : SubscriptionStatus::Grace;
        $subscription->fill(['status' => $status, 'status_since' => now(), 'last_reminder' => null]);
        $until = $this->stageEnds($organization, $subscription)->setTimezone($organization->timezone)->format('d M Y');

        $status === SubscriptionStatus::PastDue
            ? $this->tellOwners($organization, 'Your subscription payment is due', "The paid period has ended. Everything keeps working until {$until}; please pay before then.", asksToPay: true)
            : $this->tellOwners($organization, $wasTrial ? 'Your trial has ended' : 'Your subscription is unpaid', "Until {$until} you can work as usual, but not add members or workspaces. After that the organization is suspended. Your data is kept.", asksToPay: true);

        return ['subscription.'.$status->value, 'Subscription '.($status === SubscriptionStatus::PastDue ? 'past due' : 'in its grace period').' until '.$until, []];
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function end(Organization $organization, Subscription $subscription, ?string $reason): array
    {
        $subscription->fill(['status' => SubscriptionStatus::Cancelled, 'status_since' => now(), 'cancelled_at' => now(), 'cancel_reason' => $reason, 'cancel_at_period_end' => false, 'next_plan' => null, 'next_plan_at' => null, 'last_reminder' => null]);

        if ($organization->isActive()) {
            $organization->forceFill(['status' => OrganizationStatus::Suspended, 'suspended_at' => now(), 'suspension_reason' => SuspensionReason::Subscription])->save();
        }

        $this->tellOwners($organization, 'Your subscription has ended', 'The organization is suspended. Its data is kept, and it works again as soon as a plan is paid for.', asksToPay: true);
        TenantContext::run(null, fn () => $this->alerts->raise('subscription.ended.'.$organization->getKey(), AlertSeverity::Info, "{$organization->name}'s subscription has ended", $reason));

        return ['subscription.cancelled', 'Subscription ended', ['reason' => $reason]];
    }

    /**
     * Tell the owners, once for each day count, that the trial or the paid
     * period is about to end.
     */
    private function remind(Organization $organization, Subscription $subscription): Subscription
    {
        $ends = in_array($subscription->status, [SubscriptionStatus::Trialing, SubscriptionStatus::Active], true) ? $this->stageEnds($organization, $subscription) : null;

        $days = $ends === null ? null : collect((array) config('fynnhub.subscriptions.remind_days_before'))->map(intval(...))->sort()->first(fn (int $days): bool => now()->diffInDays($ends) <= $days);
        $reminder = $days === null ? null : $ends->toDateString().':'.$days;

        if ($reminder === null || $subscription->last_reminder === $reminder) {
            return $subscription;
        }

        $subscription->forceFill(['last_reminder' => $reminder])->save();
        $on = $ends->setTimezone($organization->timezone)->format('d M Y');

        match (true) {
            $subscription->status === SubscriptionStatus::Trialing => $this->tellOwners($organization, "Your trial ends on {$on}", 'Choose a plan to keep using FLI without a break.', asksToPay: true),
            $subscription->cancel_at_period_end => $this->tellOwners($organization, "Your subscription ends on {$on}", 'You asked for it to end. Resume it before then to keep using FLI.'),
            default => $this->tellOwners($organization, "Your subscription renews on {$on}", "The next period of the {$organization->plan->getLabel()} plan starts then.", asksToPay: true),
        };

        return $subscription;
    }

    /**
     * Change the subscription under a lock and audit it. The callback
     * returns the audit action, its description and details, or null when
     * there is nothing to do after all.
     *
     * @param  Closure(Organization, Subscription): (array{0: string, 1: string, 2: array<string, mixed>}|null)  $change
     */
    private function change(Organization $organization, ?User $by, Closure $change): Subscription
    {
        $this->for($organization);

        // As the organization itself, so the entry lands in its own audit
        // trail when a platform administrator works from another one.
        return TenantContext::run($organization, fn (): Subscription => DB::transaction(function () use ($organization, $by, $change): Subscription {
            // Members and workspaces are added under the same lock, so a plan
            // cannot shrink while its last place is being taken.
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $subscription = Subscription::query()->where('organization_id', $locked->getKey())->lockForUpdate()->firstOrFail();
            $before = $subscription->status;
            $entry = $change($locked, $subscription);

            if ($entry !== null) {
                $subscription->save();
                $this->audit->log($entry[0], $entry[1], $locked, ['organization_id' => $locked->getKey(), 'from_status' => $before->value, 'to_status' => $subscription->status->value, 'period_end' => $subscription->current_period_end?->toIso8601String(), ...$entry[2]], $by);
            }

            $organization->refresh();

            return $subscription;
        }));
    }

    /**
     * Tell every owner in the panel and by email, with a link to pay online
     * when that is asked of them and possible.
     */
    public function tellOwners(Organization $organization, string $headline, string $detail, bool $asksToPay = false): void
    {
        $owners = Membership::query()->where('organization_id', $organization->getKey())->where('role', UserRole::Owner)->where('is_active', true)->with('user')->get()->pluck('user')->filter();

        DB::afterCommit(fn () => Notification::send($owners, (new SubscriptionNotice($organization, $headline, $detail))->askingToPay($asksToPay)));
    }

    private function refuseUnlessFits(Organization $organization, Plan $plan): void
    {
        $problems = $this->entitlements->problemsWith($organization, $plan);

        if ($problems !== []) {
            $this->refuse("The {$plan->getLabel()} plan is too small. ".implode(' ', $problems));
        }
    }

    private function refuseUnlessSelfService(Subscription $subscription): void
    {
        if ($subscription->status !== SubscriptionStatus::Active || $subscription->current_period_end === null) {
            $this->refuse($subscription->isManaged() ? 'This subscription is managed by the platform. Ask the platform team to change it.' : 'Only an active, paid subscription can be changed this way.');
        }
    }

    private function refuseWhenPaidPlanIsComing(Subscription $subscription): void
    {
        if ($subscription->next_plan_at !== null) {
            $this->refuse("The {$subscription->next_plan->getLabel()} plan is already paid for from ".$subscription->next_plan_at->toDateString().'.');
        }
    }

    /**
     * The platform's own organization cannot be shut out of FLI.
     */
    private function refuseForPlatformOrganization(Organization $organization): void
    {
        if ($organization->slug === config('fynnhub.default_organization.slug')) {
            $this->refuse('This is the platform\'s own organization. It cannot be suspended or cancelled.');
        }
    }

    private static function planRequestKey(Organization $organization): string
    {
        return 'subscription.plan_requested.'.$organization->getKey();
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['plan' => $message]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function nothingPlanned(): array
    {
        return ['next_plan' => null, 'next_plan_at' => null, 'cancel_at_period_end' => false, 'cancel_reason' => null, 'cancelled_at' => null, 'last_reminder' => null];
    }
}
