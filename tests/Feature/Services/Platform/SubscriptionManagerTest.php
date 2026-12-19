<?php

use App\Enums\AlertStatus;
use App\Enums\BillingInterval;
use App\Enums\OperatingMode;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Enums\SuspensionReason;
use App\Enums\UserRole;
use App\Enums\WorkspaceAccess;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\SubscriptionNotice;
use App\Services\Platform\Entitlements;
use App\Services\Platform\MembershipManager;
use App\Services\Platform\OrganizationProvisioner;
use App\Services\Platform\SubscriptionManager;
use App\Services\Platform\UsageMeter;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2027-01-31 10:00:00');
    $this->owner = User::factory()->role(UserRole::Owner)->create();
    $this->manager = app(SubscriptionManager::class);
});

/**
 * Puts the test's organization on a plan, paid monthly from now.
 */
function payFor(Plan $plan): Subscription
{
    test()->organization->update(['plan' => Plan::Trial]);

    return test()->manager->activate(test()->organization, $plan, BillingInterval::Monthly);
}

/**
 * Runs the scheduled command some days from now and returns where the
 * organization's subscription then stands.
 */
function subscriptionAfter(int $days): SubscriptionStatus
{
    test()->travel($days)->days();
    test()->artisan('fynnhub:subscriptions')->assertSuccessful();

    return test()->organization->subscription()->sole()->status;
}

/**
 * @return list<string>
 */
function noticesTo(User $user): array
{
    return Notification::sent($user, SubscriptionNotice::class)->map(fn (SubscriptionNotice $notice): string => $notice->headline)->all();
}

it('starts a new organization on a trial, and a platform plan without an end', function () {
    $provisioner = app(OrganizationProvisioner::class);
    $trial = TenantContext::run(null, fn (): Organization => $provisioner->provision(['name' => 'Acme', 'operating_mode' => OperatingMode::Business]));
    $managed = TenantContext::run(null, fn (): Organization => $provisioner->provision(['name' => 'Birla', 'operating_mode' => OperatingMode::Agency, 'plan' => Plan::Agency]));

    expect($trial->subscription->status)->toBe(SubscriptionStatus::Trialing)
        ->and($trial->trial_ends_at)->toEqual(now()->addDays(30))
        ->and($managed->subscription->isManaged())->toBeTrue();
});

it('never lapses a subscription the platform manages', function () {
    expect($this->manager->for($this->organization)->isManaged())->toBeTrue()
        ->and(subscriptionAfter(4000))->toBe(SubscriptionStatus::Active)
        ->and(noticesTo($this->owner))->toBe([]);
});

it('takes an unpaid subscription through past due and grace before suspending the organization', function () {
    payFor(Plan::Business);

    expect($this->organization->subscription->current_period_end->toDateString())->toBe('2027-02-28')
        ->and(subscriptionAfter(28))->toBe(SubscriptionStatus::PastDue)
        ->and(subscriptionAfter(6))->toBe(SubscriptionStatus::PastDue)
        ->and(app(Entitlements::class)->canAddSeat($this->organization))->toBeTrue()
        ->and(subscriptionAfter(1))->toBe(SubscriptionStatus::Grace)
        ->and(app(Entitlements::class)->canAddSeat($this->organization))->toBeFalse()
        ->and(subscriptionAfter(6))->toBe(SubscriptionStatus::Grace)
        ->and($this->organization->fresh()->isActive())->toBeTrue()
        ->and(subscriptionAfter(1))->toBe(SubscriptionStatus::Cancelled)
        ->and($this->organization->fresh())
        ->status->toBe(OrganizationStatus::Suspended)
        ->suspension_reason->toBe(SuspensionReason::Subscription)
        ->and(noticesTo($this->owner))->toBe(['Your subscription payment is due', 'Your subscription is unpaid', 'Your subscription has ended'])
        ->and(Alert::query()->withoutGlobalScopes()->whereNull('organization_id')->sole()->key)->toBe('subscription.ended.'.$this->organization->id);
});

it('gives the full notice of each stage even when the command did not run for a long time', function () {
    payFor(Plan::Business);

    expect(subscriptionAfter(300))->toBe(SubscriptionStatus::PastDue)
        ->and(subscriptionAfter(1))->toBe(SubscriptionStatus::PastDue)
        ->and(subscriptionAfter(6))->toBe(SubscriptionStatus::Grace);
});

it('ends a trial in grace, and lets it be extended', function () {
    $this->organization->update(['plan' => Plan::Trial, 'trial_ends_at' => now()->addDays(5)]);

    expect(subscriptionAfter(5))->toBe(SubscriptionStatus::Grace)
        ->and(noticesTo($this->owner))->toBe(['Your trial has ended']);

    $this->manager->extendTrial($this->organization, CarbonImmutable::now()->addDays(10));

    expect($this->organization->subscription()->sole()->status)->toBe(SubscriptionStatus::Trialing)
        ->and(subscriptionAfter(9))->toBe(SubscriptionStatus::Trialing)
        ->and(subscriptionAfter(1))->toBe(SubscriptionStatus::Grace)
        ->and(fn () => $this->manager->extendTrial($this->organization, CarbonImmutable::now()->subDay()))->toThrow(ValidationException::class, 'later date');
});

it('reminds the owners once for each day count before a trial ends', function () {
    $this->organization->update(['plan' => Plan::Trial, 'trial_ends_at' => now()->addDays(10)]);

    foreach ([2, 1, 0, 1, 3, 1, 1] as $days) {
        subscriptionAfter($days);
    }

    expect(noticesTo($this->owner))->toBe(array_fill(0, 3, 'Your trial ends on 10 Feb 2027'));
});

it('renews without a gap when the payment comes late', function () {
    payFor(Plan::Business);
    subscriptionAfter(35);
    subscriptionAfter(7);

    $subscription = $this->manager->renew($this->organization);

    expect($subscription)
        ->status->toBe(SubscriptionStatus::Active)
        ->and($subscription->current_period_start->toDateString())->toBe('2027-02-28')
        ->and($subscription->current_period_end->toDateString())->toBe('2027-03-28');
});

it('refuses to renew what is not a paid period, or is set to end', function () {
    expect(fn () => $this->manager->renew($this->organization))->toThrow(ValidationException::class, 'no paid period');

    payFor(Plan::Business);
    $this->manager->cancelAtPeriodEnd($this->organization, 'Closing down', $this->owner);

    expect(fn () => $this->manager->renew($this->organization))->toThrow(ValidationException::class, 'Resume it');
});

it('refuses a plan the organization does not fit, naming every limit it is over', function () {
    payFor(Plan::Agency);
    User::factory()->count(15)->admin()->create();
    foreach (range(1, 5) as $number) {
        app(WorkspaceManager::class)->create($this->organization, ['name' => "Client {$number}"]);
    }
    app(UsageMeter::class)->increment(UsageMeter::Leads, 20_001);

    expect(fn () => $this->manager->scheduleDowngrade($this->organization, Plan::Business))
        ->toThrow(ValidationException::class, 'The Business plan is too small. You have 16 members and open invitations; it allows 15. You have 6 active workspaces; it allows 5. You have 20,001 leads this month; it allows 20,000.')
        ->and(fn () => $this->manager->activate($this->organization, Plan::Business, BillingInterval::Yearly))->toThrow(ValidationException::class, 'too small')
        ->and($this->organization->fresh()->plan)->toBe(Plan::Agency);
});

it('takes a planned smaller plan at the renewal', function () {
    payFor(Plan::Agency);
    $this->manager->scheduleDowngrade($this->organization, Plan::Business, $this->owner);
    $this->travelTo('2027-03-01 10:00:00');

    expect($this->organization->fresh()->plan)->toBe(Plan::Agency);

    $subscription = $this->manager->renew($this->organization);

    expect($this->organization->fresh()->plan)->toBe(Plan::Business)
        ->and($subscription->next_plan)->toBeNull()
        ->and($subscription->next_plan_at)->toBeNull();
});

it('keeps the larger plan until the period paid ahead for a smaller one begins', function () {
    payFor(Plan::Agency);
    $this->manager->scheduleDowngrade($this->organization, Plan::Business);
    $subscription = $this->manager->renew($this->organization);

    expect($this->organization->fresh()->plan)->toBe(Plan::Agency)
        ->and($subscription)
        ->next_plan->toBe(Plan::Business)
        ->next_plan_at->toDateTimeString()->toBe('2027-02-28 10:00:00')
        ->current_period_end->toDateTimeString()->toBe('2027-03-28 10:00:00')
        ->and(fn () => $this->manager->keepPlan($this->organization))->toThrow(ValidationException::class, 'already paid for from 2027-02-28')
        ->and(fn () => $this->manager->scheduleDowngrade($this->organization, Plan::Business))->toThrow(ValidationException::class, 'already paid for');

    // Another period ahead, and an end after it, leave the paid change where it was.
    expect($this->manager->renew($this->organization)->next_plan_at->toDateTimeString())->toBe('2027-02-28 10:00:00')
        ->and($this->manager->cancelAtPeriodEnd($this->organization))->next_plan->toBe(Plan::Business)->next_plan_at->not->toBeNull();
    $this->manager->resume($this->organization);

    subscriptionAfter(27);
    expect($this->organization->fresh()->plan)->toBe(Plan::Agency);

    $this->travelTo('2027-02-28 10:00:01');
    $this->artisan('fynnhub:subscriptions')->assertSuccessful();

    expect($this->organization->fresh())
        ->plan->toBe(Plan::Business)
        ->subscription->next_plan->toBeNull()
        ->subscription->next_plan_at->toBeNull()
        ->subscription->status->toBe(SubscriptionStatus::Active)
        ->and(AuditLog::query()->latest('id')->first())->action->toBe('subscription.plan_started')->organization_id->toBe($this->organization->id);
});

it('keeps the larger plan when the smaller one paid ahead no longer fits, and tells the owners and the platform', function () {
    payFor(Plan::Agency);
    $this->manager->scheduleDowngrade($this->organization, Plan::Business);
    $this->manager->renew($this->organization);
    User::factory()->count(15)->admin()->create();

    subscriptionAfter(29);

    expect($this->organization->fresh())->plan->toBe(Plan::Agency)->subscription->next_plan_at->toBeNull()
        ->and(noticesTo($this->owner))->toContain('Still on the Agency plan')
        ->and(Alert::query()->withoutGlobalScopes()->sole())
        ->organization_id->toBeNull()
        ->title->toBe("{$this->organization->name} stays on the Agency plan");

    $this->manager->activate($this->organization, Plan::Agency, BillingInterval::Monthly);

    expect(Alert::query()->withoutGlobalScopes()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('plans no change when the current plan is paid for ahead, so a smaller one can still be chosen', function () {
    $this->manager->activate($this->organization, Plan::Agency, BillingInterval::Monthly);

    expect($this->manager->renew($this->organization, plan: Plan::Agency))
        ->next_plan->toBeNull()
        ->next_plan_at->toBeNull()
        ->and($this->manager->scheduleDowngrade($this->organization, Plan::Business)->next_plan)->toBe(Plan::Business);
});

it('renews for the plan and the interval that were paid for', function () {
    payFor(Plan::Agency);
    $this->travelTo('2027-03-03 10:00:00');
    $this->artisan('fynnhub:subscriptions');

    $subscription = $this->manager->renew($this->organization, plan: Plan::Business, interval: BillingInterval::Yearly);

    expect($this->organization->fresh()->plan)->toBe(Plan::Business)
        ->and($subscription)
        ->status->toBe(SubscriptionStatus::Active)
        ->billing_interval->toBe(BillingInterval::Yearly)
        ->next_plan->toBeNull()
        ->current_period_end->toDateTimeString()->toBe('2028-02-28 10:00:00');
});

it('keeps the plan at the renewal when the organization has outgrown the planned one, and says why', function () {
    payFor(Plan::Agency);
    $this->manager->scheduleDowngrade($this->organization, Plan::Business);
    User::factory()->count(15)->admin()->create();
    $this->travelTo('2027-03-01 10:00:00');

    expect($this->manager->renew($this->organization)->status)->toBe(SubscriptionStatus::Active)
        ->and($this->organization->fresh()->plan)->toBe(Plan::Agency);
    Notification::assertSentTo($this->owner, fn (SubscriptionNotice $notice): bool => $notice->headline === 'Still on the Agency plan' && str_contains($notice->detail, '16 members'));
});

it('lets a planned change be dropped, and refuses one that is not smaller', function () {
    payFor(Plan::Business);

    expect(fn () => $this->manager->scheduleDowngrade($this->organization, Plan::Agency))->toThrow(ValidationException::class, 'smaller plan')
        ->and(fn () => $this->manager->scheduleDowngrade($this->organization, Plan::Business))->toThrow(ValidationException::class, 'smaller plan')
        ->and(fn () => $this->manager->scheduleDowngrade($this->organization, Plan::Trial))->toThrow(ValidationException::class, 'smaller plan')
        ->and(fn () => $this->manager->keepPlan($this->organization))->toThrow(ValidationException::class, 'No plan change');

    $this->manager->activate($this->organization, Plan::Agency, BillingInterval::Monthly);
    $this->manager->scheduleDowngrade($this->organization, Plan::Business);

    expect($this->manager->keepPlan($this->organization)->next_plan)->toBeNull();
});

it('ends at the period\'s end when asked to, unless resumed', function () {
    payFor(Plan::Business);
    $this->manager->cancelAtPeriodEnd($this->organization, 'Closing down', $this->owner);

    expect(subscriptionAfter(27))->toBe(SubscriptionStatus::Active)
        ->and($this->manager->resume($this->organization)->cancel_at_period_end)->toBeFalse()
        ->and(fn () => $this->manager->resume($this->organization))->toThrow(ValidationException::class, 'not set to end');

    $this->manager->cancelAtPeriodEnd($this->organization, 'Closing down');

    expect(subscriptionAfter(1))->toBe(SubscriptionStatus::Cancelled)
        ->and($this->organization->subscription()->sole()->cancel_reason)->toBe('Closing down');
});

it('leaves a subscription the platform manages to the platform', function (Closure $change) {
    expect(fn () => $change($this->manager, $this->organization))->toThrow(ValidationException::class, 'managed by the platform');
})->with([
    'a smaller plan' => [fn (SubscriptionManager $manager, Organization $organization) => $manager->scheduleDowngrade($organization, Plan::Business)],
    'an end' => [fn (SubscriptionManager $manager, Organization $organization) => $manager->cancelAtPeriodEnd($organization)],
]);

it('lifts only the suspension that the lapse caused when a plan is paid for again', function (SuspensionReason $reason, OrganizationStatus $expected) {
    payFor(Plan::Business);
    $this->manager->cancelNow($this->organization, 'Unpaid');
    $this->organization->update(['suspension_reason' => $reason]);

    $this->manager->activate($this->organization, Plan::Business, BillingInterval::Monthly);

    expect($this->organization->fresh()->status)->toBe($expected)
        ->and($this->organization->subscription()->sole()->status)->toBe(SubscriptionStatus::Active);
})->with([
    'the lapse' => [SuspensionReason::Subscription, OrganizationStatus::Active],
    'the platform' => [SuspensionReason::Platform, OrganizationStatus::Suspended],
]);

it('audits every change with who made it and where the subscription went', function () {
    payFor(Plan::Agency);
    $this->manager->scheduleDowngrade($this->organization, Plan::Business, $this->owner);
    $this->manager->keepPlan($this->organization, $this->owner);
    $this->manager->cancelAtPeriodEnd($this->organization, 'Closing down', $this->owner);
    $this->manager->resume($this->organization, $this->owner);
    $this->manager->renew($this->organization);
    $this->manager->cancelNow($this->organization, 'Asked by phone', $this->owner);

    $entries = AuditLog::query()->where('action', 'like', 'subscription.%')->orderBy('id')->get();

    expect($entries->pluck('action')->all())->toBe(['subscription.activated', 'subscription.downgrade_planned', 'subscription.downgrade_dropped', 'subscription.cancellation_planned', 'subscription.resumed', 'subscription.renewed', 'subscription.cancelled'])
        ->and($entries->last())
        ->user_id->toBe($this->owner->id)
        ->organization_id->toBe($this->organization->id)
        ->and($entries->last()->properties)->toMatchArray(['from_status' => 'active', 'to_status' => 'cancelled', 'reason' => 'Asked by phone']);
});

it('adds no workspace in grace, whatever the plan allows', function () {
    $this->manager->for($this->organization)->update(['status' => SubscriptionStatus::Grace]);

    expect(fn () => app(WorkspaceManager::class)->create($this->organization, ['name' => 'New client']))->toThrow(ValidationException::class)
        ->and(Workspace::query()->count())->toBe(1);
});

it('says in grace that the subscription is unpaid, not that the plan is full', function () {
    $this->manager->for($this->organization)->update(['status' => SubscriptionStatus::Grace]);

    expect(fn () => app(WorkspaceManager::class)->create($this->organization, ['name' => 'New client']))->toThrow(ValidationException::class, 'unpaid')
        ->and(fn () => app(MembershipManager::class)->invite($this->organization, 'new@example.test', UserRole::Admin, WorkspaceAccess::All, [], $this->owner))->toThrow(ValidationException::class, 'unpaid');
});

it('does not hold one organization back for another\'s unpaid subscription', function () {
    $this->manager->for(Organization::factory()->create())->update(['status' => SubscriptionStatus::Grace]);

    expect(app(Entitlements::class)->canAddSeat($this->organization))->toBeTrue();
});

it('pays a year at a time when yearly', function () {
    $subscription = $this->manager->activate($this->organization, Plan::Business, BillingInterval::Yearly);

    expect($subscription->current_period_end->toDateString())->toBe('2028-01-31');
});

it('lets an organization take a plan it exactly fills, archived workspaces not counted', function () {
    payFor(Plan::Agency);
    User::factory()->count(14)->admin()->create();
    Workspace::factory()->count(4)->create();
    Workspace::factory()->create(['status' => 'archived']);

    expect($this->manager->scheduleDowngrade($this->organization, Plan::Business)->next_plan)->toBe(Plan::Business);
});

it('leaves the trial behind when a plan is paid for, and takes no trial as a plan', function () {
    $this->organization->update(['trial_ends_at' => now()->addDay()]);
    payFor(Plan::Business);

    expect($this->organization->fresh()->trial_ends_at)->toBeNull()
        ->and(fn () => $this->manager->activate($this->organization, Plan::Trial, null))->toThrow(ValidationException::class, 'not a paid plan')
        ->and(fn () => $this->manager->extendTrial($this->organization, CarbonImmutable::now()->addWeek()))->toThrow(ValidationException::class, 'not on a trial');

    $this->organization->subscription()->sole()->update(['status' => SubscriptionStatus::Grace]);

    expect(fn () => $this->manager->extendTrial($this->organization, CarbonImmutable::now()->addWeek()))->toThrow(ValidationException::class, 'not on a trial');
});

it('ends once, and is not renewed after it has ended', function () {
    payFor(Plan::Business);
    $this->manager->cancelNow($this->organization, 'Asked by phone');

    expect(fn () => $this->manager->cancelNow($this->organization))->toThrow(ValidationException::class, 'already ended')
        ->and(fn () => $this->manager->renew($this->organization))->toThrow(ValidationException::class, 'no paid period');
});

it('drops a planned smaller plan when the subscription is set to end, which is asked only once', function () {
    payFor(Plan::Agency);
    $this->manager->scheduleDowngrade($this->organization, Plan::Business);

    expect($this->manager->cancelAtPeriodEnd($this->organization)->next_plan)->toBeNull()
        ->and(fn () => $this->manager->cancelAtPeriodEnd($this->organization))->toThrow(ValidationException::class, 'already set to end');
});

it('reminds the owners that a subscription they cancelled is about to end', function () {
    payFor(Plan::Business);
    $this->manager->cancelAtPeriodEnd($this->organization);

    subscriptionAfter(25);

    expect(noticesTo($this->owner))->toBe(['Your subscription ends on 28 Feb 2027']);
});

it('keeps past due and grace as long as each is configured', function () {
    config(['fynnhub.subscriptions.past_due_days' => 3, 'fynnhub.subscriptions.grace_days' => 10]);
    payFor(Plan::Business);

    expect(subscriptionAfter(28))->toBe(SubscriptionStatus::PastDue)
        ->and(subscriptionAfter(3))->toBe(SubscriptionStatus::Grace)
        ->and(subscriptionAfter(9))->toBe(SubscriptionStatus::Grace)
        ->and(subscriptionAfter(1))->toBe(SubscriptionStatus::Cancelled);
});

it('tells only the active owners of the organization', function () {
    $others = [
        User::factory()->role(UserRole::Admin)->create(),
        User::factory()->role(UserRole::Owner, Organization::factory()->create())->create(),
        $left = User::factory()->role(UserRole::Owner)->create(),
    ];
    $left->memberships()->update(['is_active' => false]);
    payFor(Plan::Business);

    $this->manager->cancelNow($this->organization);

    Notification::assertSentTo($this->owner, SubscriptionNotice::class);
    Notification::assertNotSentTo($others, SubscriptionNotice::class);
});

it('suspends an organization for the platform and reinstates it, its subscription standing still', function () {
    payFor(Plan::Business);
    $this->manager->suspend($this->organization, 'Reported for spam', $this->owner);

    expect($this->organization->fresh())
        ->status->toBe(OrganizationStatus::Suspended)
        ->suspension_reason->toBe(SuspensionReason::Platform)
        ->and(subscriptionAfter(60))->toBe(SubscriptionStatus::Active)
        ->and(AuditLog::query()->where('action', 'organization.suspended')->sole()->properties['reason'])->toBe('Reported for spam')
        ->and(fn () => $this->manager->suspend($this->organization, 'Again', $this->owner))->toThrow(ValidationException::class, 'already suspended');

    $this->manager->reinstate($this->organization, $this->owner);

    expect($this->organization->fresh())
        ->status->toBe(OrganizationStatus::Active)
        ->suspended_at->toBeNull()
        ->suspension_reason->toBeNull()
        ->and(fn () => $this->manager->reinstate($this->organization, $this->owner))->toThrow(ValidationException::class, 'not suspended');
});

it('keeps a suspension by the platform when the subscription ends, and lifts none while it has ended', function () {
    payFor(Plan::Business);
    $this->manager->suspend($this->organization, 'Reported for spam', $this->owner);
    $this->manager->cancelNow($this->organization);

    expect($this->organization->fresh()->suspension_reason)->toBe(SuspensionReason::Platform)
        ->and(fn () => $this->manager->reinstate($this->organization, $this->owner))->toThrow(ValidationException::class, 'has ended');
});

it('never shuts the platform\'s own organization out', function () {
    config(['fynnhub.default_organization.slug' => $this->organization->slug]);

    expect(fn () => $this->manager->suspend($this->organization, 'By mistake', $this->owner))->toThrow(ValidationException::class, 'own organization')
        ->and(fn () => $this->manager->cancelNow($this->organization))->toThrow(ValidationException::class, 'own organization');
});

it('asks the platform for a plan once, until it is set', function () {
    payFor(Plan::Business);
    $this->manager->requestPlan($this->organization, Plan::Agency, $this->owner);
    $this->manager->requestPlan($this->organization, Plan::Enterprise, $this->owner);

    $request = Alert::query()->withoutGlobalScopes()->whereNull('organization_id')->sole();

    expect($request)
        ->title->toBe($this->organization->name.' asks for the Enterprise plan')
        ->status->toBe(AlertStatus::Open)
        ->and(AuditLog::query()->where('action', 'subscription.plan_requested')->count())->toBe(2);

    $this->manager->activate($this->organization, Plan::Enterprise, BillingInterval::Yearly);

    expect($request->fresh()->status)->toBe(AlertStatus::Resolved);
});

it('refuses to ask for the trial, the plan in force or one that is too small', function (Plan $plan, string $message) {
    User::factory()->count(15)->admin()->create();

    expect(fn () => $this->manager->requestPlan($this->organization, $plan, $this->owner))->toThrow(ValidationException::class, $message);
})->with([
    'the trial' => [Plan::Trial, 'another plan'],
    'the plan in force' => [Plan::Enterprise, 'another plan'],
    'one that is too small' => [Plan::Business, 'too small'],
]);

it('moves the others on when one organization\'s subscription cannot be read, and reports the failure', function () {
    $other = Organization::factory()->plan(Plan::Trial)->create(['trial_ends_at' => now()->subHour()]);
    $this->manager->for($this->organization);
    DB::table('subscriptions')->where('organization_id', $this->organization->id)->update(['status' => 'unknown']);

    $this->artisan('fynnhub:subscriptions')->assertFailed();

    expect($other->subscription()->sole()->status)->toBe(SubscriptionStatus::Grace);
});
