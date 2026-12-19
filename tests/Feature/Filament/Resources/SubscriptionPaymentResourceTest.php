<?php

use App\Enums\Plan;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\UserRole;
use App\Filament\Resources\SubscriptionPayments\Pages\ListSubscriptionPayments;
use App\Filament\Resources\SubscriptionPayments\SubscriptionPaymentResource;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    sellSubscriptionsOnline();
    $this->razorpay = razorpay();
    $this->customer = inAnotherOrganization(fn (): Organization => Organization::factory()->plan(Plan::Trial)->create(['name' => 'Sen Finance']));
    $this->payment = SubscriptionPayment::factory()->for($this->customer)->create(['provider_checkout_id' => 'plink_1']);
    $this->razorpay->links['plink_1'] = ['id' => 'plink_1', 'amount' => 590000, 'amount_paid' => 0, 'currency' => 'INR', 'status' => 'created', 'payments' => null];
    $this->admin = User::factory()->platformAdmin()->role(UserRole::Owner)->create();
    $this->actingAs($this->admin);
});

it('shows every organization\'s payments, and asks the provider about an open one', function () {
    $this->razorpay->pay('plink_1');

    Livewire::test(ListSubscriptionPayments::class)
        ->assertSeeInOrder(['Sen Finance', 'Business', 'Monthly, new subscription', '5,900.00', 'Open'])
        ->assertActionHidden(TestAction::make('apply')->table($this->payment))
        ->assertActionHidden(TestAction::make('handled')->table($this->payment))
        ->callAction(TestAction::make('check')->table($this->payment))
        ->assertNotified('The payment is up to date')
        ->assertSee(['Paid', 'FE/'])
        ->assertActionHidden(TestAction::make('check')->table($this->payment));

    expect($this->customer->fresh()->plan)->toBe(Plan::Business)
        ->and(SubscriptionPaymentResource::getNavigationBadge())->toBeNull();
});

it('says so when the provider does not answer', function () {
    $this->razorpay->isDown = true;

    Livewire::test(ListSubscriptionPayments::class)
        ->callAction(TestAction::make('check')->table($this->payment))
        ->assertNotified('The provider did not answer');
});

it('lets a platform administrator apply a payment that needed attention', function () {
    $this->payment->update(['status' => SubscriptionPaymentStatus::Attention, 'problem' => 'The platform has suspended this organization.', 'received_amount' => 5900, 'provider_payment_id' => 'pay_1', 'paid_at' => now()]);

    expect(SubscriptionPaymentResource::getNavigationBadge())->toBe('1');

    Livewire::test(ListSubscriptionPayments::class)
        ->assertSee(['Needs attention', 'The platform has suspended this organization.'])
        ->callAction(TestAction::make('apply')->table($this->payment))
        ->assertNotified('The payment is applied');

    expect($this->payment->fresh())->status->toBe(SubscriptionPaymentStatus::Paid)->invoice_id->not->toBeNull()
        ->and($this->customer->fresh()->plan)->toBe(Plan::Business);
});

it('says why a payment still cannot be applied', function () {
    $this->payment->update(['status' => SubscriptionPaymentStatus::Attention, 'received_amount' => 100]);

    Livewire::test(ListSubscriptionPayments::class)
        ->callAction(TestAction::make('apply')->table($this->payment))
        ->assertNotified('Not changed');

    expect($this->payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Attention);
});

it('records what was done by hand instead', function () {
    $this->payment->update(['status' => SubscriptionPaymentStatus::Attention]);

    Livewire::test(ListSubscriptionPayments::class)
        ->callAction(TestAction::make('handled')->table($this->payment), ['note' => ''])
        ->assertHasActionErrors(['note' => 'required']);
    expect($this->payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Attention);

    Livewire::test(ListSubscriptionPayments::class)
        ->callAction(TestAction::make('handled')->table($this->payment), ['note' => 'Returned in full'])
        ->assertNotified('The payment is settled');

    expect($this->payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Handled)
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'subscription.payment_handled')->sole())->organization_id->toBe($this->customer->id)->user_id->toBe($this->admin->id)->properties->toMatchArray(['note' => 'Returned in full']);
});

it('is not for the members of an organization, its owners included', function () {
    $owner = User::factory()->role(UserRole::Owner)->create();
    $this->actingAs($owner);

    $this->get(SubscriptionPaymentResource::getUrl())->assertForbidden();
    expect($owner->can('update', $this->payment))->toBeFalse()
        ->and($this->admin->can('create', SubscriptionPayment::class))->toBeFalse()
        ->and($this->admin->can('delete', $this->payment))->toBeFalse();
});
