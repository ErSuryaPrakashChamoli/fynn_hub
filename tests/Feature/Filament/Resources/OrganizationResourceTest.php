<?php

use App\Enums\BillingInterval;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Enums\SuspensionReason;
use App\Enums\UserRole;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Organizations\Pages\ManageOrganizations;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Platform\SubscriptionManager;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2027-01-31 10:00:00');
    $this->admin = User::factory()->platformAdmin()->role(UserRole::Owner)->create();
    $this->customer = inAnotherOrganization(fn (): Organization => TenantContext::organization());
    $this->actingAs($this->admin);
});

/**
 * Runs an action on the customer's row of the platform's list.
 *
 * @param  array<string, mixed>  $data
 */
function changeCustomer(string $action, array $data = []): void
{
    Livewire::test(ManageOrganizations::class)->callAction(TestAction::make($action)->table(test()->customer), $data);
}

it('lists every organization to a platform administrator only', function () {
    Livewire::test(ManageOrganizations::class)->assertCanSeeTableRecords([$this->organization, $this->customer]);

    $this->actingAs(User::factory()->role(UserRole::Owner)->create())
        ->get(OrganizationResource::getUrl())
        ->assertForbidden();
});

it('offers no change to someone who stopped being a platform administrator with the list open', function () {
    $list = Livewire::test(ManageOrganizations::class)->assertActionVisible(TestAction::make('suspend')->table($this->customer));

    $this->admin->forceFill(['is_platform_admin' => false])->save();

    $list->assertActionHidden(TestAction::make('suspend')->table($this->customer));
});

it('filters the list by where the subscription stands', function () {
    Subscription::factory()->for($this->customer)->create(['status' => SubscriptionStatus::Grace]);
    Subscription::factory()->for($this->organization)->create();

    Livewire::test(ManageOrganizations::class)
        ->filterTable('subscription', SubscriptionStatus::Grace->value)
        ->assertCanSeeTableRecords([$this->customer])
        ->assertCanNotSeeTableRecords([$this->organization]);
});

it('sets a plan and records the next payment, in the customer\'s own audit log', function () {
    changeCustomer('setPlan', ['plan' => Plan::Agency->value, 'billing_interval' => BillingInterval::Monthly->value]);
    changeCustomer('renew');

    expect($this->customer->fresh())
        ->plan->toBe(Plan::Agency)
        ->subscription->current_period_end->toDateString()->toBe('2027-03-28')
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'like', 'subscription.%')->orderBy('id')->get()->map(fn (AuditLog $entry): array => [$entry->action, $entry->organization_id, $entry->user_id])->all())
        ->toBe([
            ['subscription.activated', $this->customer->id, $this->admin->id],
            ['subscription.renewed', $this->customer->id, $this->admin->id],
        ])
        ->and(TenantContext::id())->toBe($this->organization->id)
        ->and(filament()->getTenant()->is($this->organization))->toBeTrue();
});

it('puts an organization on a plan without an end when no interval is chosen', function () {
    changeCustomer('setPlan', ['plan' => Plan::Business->value]);

    expect($this->customer->fresh()->subscription->isManaged())->toBeTrue();
});

it('extends a trial to the end of the last day where the customer is', function () {
    $this->customer->update(['plan' => Plan::Trial, 'trial_ends_at' => now()->addDay(), 'timezone' => 'Asia/Kolkata']);
    app(SubscriptionManager::class)->for($this->customer);

    changeCustomer('extendTrial', ['until' => '2027-02-15']);

    expect($this->customer->fresh()->trial_ends_at->toDateTimeString())->toBe('2027-02-15 18:29:59');
});

it('suspends an organization and lifts the suspension', function () {
    changeCustomer('suspend', ['reason' => 'Reported for spam']);

    expect($this->customer->fresh())
        ->status->toBe(OrganizationStatus::Suspended)
        ->suspension_reason->toBe(SuspensionReason::Platform);

    changeCustomer('reinstate');

    expect($this->customer->fresh()->status)->toBe(OrganizationStatus::Active);
});

it('ends a subscription, with the notice on the platform and not on the administrator\'s own organization', function () {
    changeCustomer('cancel', ['reason' => 'Asked by phone']);

    expect($this->customer->fresh()->subscription->status)->toBe(SubscriptionStatus::Cancelled)
        ->and(Alert::query()->withoutGlobalScopes()->sole())
        ->organization_id->toBeNull()
        ->key->toBe('subscription.ended.'.$this->customer->id);
});

it('says why a change is refused and leaves the subscription as it was', function () {
    User::factory()->count(16)->role(UserRole::Owner, $this->customer)->create();

    Livewire::test(ManageOrganizations::class)
        ->callAction(TestAction::make('setPlan')->table($this->customer), ['plan' => Plan::Business->value])
        ->assertNotified('Not changed');

    expect($this->customer->fresh()->plan)->toBe(Plan::Enterprise);
});

it('offers only the changes that fit where the subscription stands', function (array $subscription, array $organization, array $offered) {
    $this->customer->update($organization);
    Subscription::factory()->for($this->customer)->create($subscription);
    $list = Livewire::test(ManageOrganizations::class);

    foreach (['renew', 'extendTrial', 'reinstate', 'suspend', 'cancel'] as $action) {
        in_array($action, $offered, true)
            ? $list->assertActionVisible(TestAction::make($action)->table($this->customer))
            : $list->assertActionHidden(TestAction::make($action)->table($this->customer));
    }
})->with([
    'a paid plan' => [[], [], ['renew', 'suspend', 'cancel']],
    'a trial' => [['status' => SubscriptionStatus::Trialing, 'billing_interval' => null], ['plan' => Plan::Trial], ['extendTrial', 'suspend', 'cancel']],
    'suspended by the platform' => [['billing_interval' => null], ['status' => OrganizationStatus::Suspended], ['reinstate', 'cancel']],
    'ended' => [['status' => SubscriptionStatus::Cancelled], ['status' => OrganizationStatus::Suspended], []],
]);
