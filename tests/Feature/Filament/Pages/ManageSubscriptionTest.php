<?php

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\ManageSubscription;
use App\Filament\Pages\Tenancy\EditOrganizationProfile;
use App\Filament\Support\SubscriptionBanner;
use App\Models\Alert;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Payments\SubscriptionCheckout;
use App\Services\Payments\SubscriptionPayments;
use App\Services\Platform\SubscriptionManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2027-01-31 10:00:00');
    $this->actingAs(User::factory()->role(UserRole::Owner)->create());
});

it('shows an owner the plan, its end and what is used of it', function () {
    app(SubscriptionManager::class)->activate($this->organization, Plan::Business, BillingInterval::Monthly);

    Livewire::test(ManageSubscription::class)
        ->assertSeeInOrder(['Business plan', 'Active', 'Paid', 'Monthly', 'Renews', '28 Feb 2027'])
        ->assertSeeInOrder(['Members and open invitations', '1', '15'])
        ->assertSee('Business (yours)');
});

it('plans a smaller plan for the renewal and lets the owner keep the current one', function () {
    app(SubscriptionManager::class)->activate($this->organization, Plan::Agency, BillingInterval::Monthly);

    Livewire::test(ManageSubscription::class)
        ->assertActionHidden('keepPlan')
        ->callAction('changePlan', ['plan' => Plan::Business->value])
        ->assertNotified('The Business plan starts at the renewal')
        ->assertSeeInOrder(['Plan from then', 'Business'])
        ->callAction('keepPlan');

    expect($this->organization->fresh())
        ->plan->toBe(Plan::Agency)
        ->subscription->next_plan->toBeNull();
});

it('asks the platform for a plan FLI cannot switch to by itself', function (Plan $current, ?BillingInterval $interval, Plan $wanted) {
    app(SubscriptionManager::class)->activate($this->organization, $current, $interval);

    Livewire::test(ManageSubscription::class)
        ->callAction('changePlan', ['plan' => $wanted->value])
        ->assertNotified('The platform team has been told');

    expect($this->organization->fresh()->plan)->toBe($current)
        ->and(Alert::query()->withoutGlobalScopes()->sole())
        ->organization_id->toBeNull()
        ->title->toBe("{$this->organization->name} asks for the {$wanted->getLabel()} plan");
})->with([
    'a larger plan' => [Plan::Business, BillingInterval::Monthly, Plan::Agency],
    'a smaller one than a plan the platform manages' => [Plan::Agency, null, Plan::Business],
]);

it('ends with the paid period when the owner asks, unless they change their mind', function () {
    app(SubscriptionManager::class)->activate($this->organization, Plan::Business, BillingInterval::Monthly);

    $page = Livewire::test(ManageSubscription::class)
        ->assertActionHidden('resume')
        ->callAction('cancel', ['reason' => 'Closing down'])
        ->assertActionHidden('cancel')
        ->assertSeeInOrder(['Ends', '28 Feb 2027']);

    expect($this->organization->subscription()->sole())
        ->cancel_at_period_end->toBeTrue()
        ->cancel_reason->toBe('Closing down');

    $page->callAction('resume');

    expect($this->organization->subscription()->sole()->cancel_at_period_end)->toBeFalse();
});

it('offers no end for a subscription the platform manages', function () {
    Livewire::test(ManageSubscription::class)
        ->assertSee('The platform manages this subscription')
        ->assertActionHidden('cancel');
});

it('shows the plan in the organization settings without letting anyone change it there', function () {
    $this->actingAs(User::factory()->platformAdmin()->role(UserRole::Owner)->create());

    Livewire::test(EditOrganizationProfile::class)
        ->assertSee('Enterprise')
        ->set('data.plan', Plan::Trial->value)
        ->set('data.status', 'suspended')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->organization->fresh())
        ->plan->toBe(Plan::Enterprise)
        ->isActive()->toBeTrue();
});

it('tells the owners on every page what is about to happen to the subscription', function (array $organization, array $subscription, ?string $expected) {
    $this->organization->update($organization);
    Subscription::factory()->for($this->organization)->create($subscription);

    $message = app(SubscriptionBanner::class)->message();

    expect($message)->toBe($expected);
})->with([
    'a trial near its end' => [['plan' => Plan::Trial, 'trial_ends_at' => '2027-02-07 10:00:00'], ['status' => SubscriptionStatus::Trialing], 'Your trial ends on 07 Feb 2027. Choose a plan to keep using FLI without a break.'],
    'a trial with time left' => [['plan' => Plan::Trial, 'trial_ends_at' => '2027-02-07 10:00:01'], ['status' => SubscriptionStatus::Trialing], null],
    'past due' => [[], ['status' => SubscriptionStatus::PastDue, 'status_since' => '2027-01-30 10:00:00'], 'Your subscription payment is due. Everything keeps working until 06 Feb 2027.'],
    'grace' => [[], ['status' => SubscriptionStatus::Grace, 'status_since' => '2027-01-30 10:00:00'], 'Your subscription is unpaid. No members or workspaces can be added, and the organization is suspended on 06 Feb 2027 unless a plan is paid for.'],
    'set to end soon' => [[], ['cancel_at_period_end' => true, 'current_period_end' => '2027-02-03 10:00:00'], 'Your subscription ends on 03 Feb 2027.'],
    'renewing soon' => [[], ['current_period_end' => '2027-02-03 10:00:00'], null],
    'managed by the platform' => [[], ['billing_interval' => null, 'current_period_end' => null], null],
]);

it('shows the subscription notice to owners only', function (UserRole $role, bool $isShown) {
    Subscription::factory()->for($this->organization)->create(['status' => SubscriptionStatus::PastDue]);

    $response = $this->actingAs(User::factory()->role($role)->create())->get(Dashboard::getUrl());

    $isShown ? $response->assertSee('Your subscription payment is due') : $response->assertDontSee('Your subscription payment is due');
})->with([
    'an owner' => [UserRole::Owner, true],
    'an administrator' => [UserRole::Admin, false],
]);

it('takes an owner to the payment page when FLI can be paid for online', function () {
    Livewire::test(ManageSubscription::class)->assertActionHidden('pay');

    sellSubscriptionsOnline();
    $this->organization->update(['plan' => Plan::Trial]);
    app(SubscriptionManager::class)->for($this->organization)->update(['status' => SubscriptionStatus::Trialing]);

    Livewire::test(ManageSubscription::class)
        ->assertActionVisible('pay')
        ->assertActionHasUrl('pay', app(SubscriptionCheckout::class)->payUrl($this->organization));
});

it('lists the organization\'s own payments with their invoices', function () {
    sellSubscriptionsOnline();
    $razorpay = razorpay();
    $this->organization->update(['plan' => Plan::Trial]);
    app(SubscriptionManager::class)->for($this->organization)->update(['status' => SubscriptionStatus::Trialing]);
    $payment = app(SubscriptionCheckout::class)->start($this->organization, Plan::Business, BillingInterval::Monthly, ['name' => 'Own Ltd', 'address' => 'Pune', 'state_code' => '27']);
    $razorpay->pay($payment->provider_checkout_id);
    app(SubscriptionPayments::class)->check($payment);
    SubscriptionPayment::factory()->create(['status' => SubscriptionPaymentStatus::Paid, 'paid_at' => now(), 'amount' => 7777]);

    Livewire::test(ManageSubscription::class)
        ->assertSeeInOrder(['Payments', '31 Jan 2027', 'Business, monthly', '31 Jan 2027 to 28 Feb 2027', '5,900.00', 'FE/26-27/0001'])
        ->assertSee('/subscription/payments/'.$payment->reference.'/invoice?expires=', escape: false)
        ->assertDontSee('7,777');
});

it('shows a payment the platform still has to apply, and nothing about unpaid pages', function () {
    SubscriptionPayment::factory()->for($this->organization)->create(['status' => SubscriptionPaymentStatus::Attention, 'paid_at' => now()]);
    SubscriptionPayment::factory()->for($this->organization)->create(['amount' => 8888]);

    Livewire::test(ManageSubscription::class)->assertSee('Our team is completing this change')->assertDontSee('8,888');
});

it('says when a smaller plan that is already paid for begins, and no longer offers to drop it', function () {
    $manager = app(SubscriptionManager::class);
    $manager->activate($this->organization, Plan::Agency, BillingInterval::Monthly);
    $manager->scheduleDowngrade($this->organization, Plan::Business);
    $manager->renew($this->organization);

    Livewire::test(ManageSubscription::class)
        ->assertSeeInOrder(['Agency plan', 'Plan from 28 Feb 2027', 'Business'])
        ->assertActionHidden('keepPlan');
});
