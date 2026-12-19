<?php

use App\Enums\BillingInterval;
use App\Enums\OrganizationStatus;
use App\Enums\Plan;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\UserRole;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Notifications\SubscriptionNotice;
use App\Services\Payments\SubscriptionCheckout;
use App\Services\Payments\SubscriptionPayments;
use App\Services\Platform\SubscriptionManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2027-04-01 10:00:00');
    $this->seller = sellSubscriptionsOnline();
    $this->razorpay = razorpay();
    $this->organization->update(['name' => 'Sen & Sons', 'plan' => Plan::Trial, 'trial_ends_at' => now()->addDays(10)]);
    $this->payUrl = app(SubscriptionCheckout::class)->payUrl($this->organization);
});

/**
 * @param  array<string, ?string>  $changes
 * @return array<string, ?string>
 */
function payForm(array $changes = []): array
{
    return ['plan' => 'business:monthly', 'name' => 'Sen & Sons Pvt Ltd', 'address' => '4 MG Road', 'state_code' => '29', 'tax_id' => '', ...$changes];
}

it('shows what each plan costs with tax to whoever has the link', function () {
    $this->get($this->payUrl)
        ->assertOk()
        ->assertSee('Sen & Sons')
        ->assertSeeInOrder(['Business, monthly', '5,900.00', 'with', '900.00', 'Business, yearly', '59,000.00', 'Agency, monthly', '17,700.00'])
        ->assertSee(['Karnataka', 'GSTIN', 'nothing is charged by itself later']);
});

it('sends the payer to the provider\'s page', function () {
    $this->post($this->payUrl, payForm())->assertRedirect('https://rzp.io/i/plink_1');

    expect(SubscriptionPayment::query()->sole())
        ->organization_id->toBe($this->organization->id)
        ->plan->toBe(Plan::Business)
        ->billing_interval->toBe(BillingInterval::Monthly)
        ->created_by_user_id->toBeNull()
        ->buyer->toBe(['name' => 'Sen & Sons Pvt Ltd', 'address' => '4 MG Road', 'tax_id' => null, 'state_code' => '29']);
});

it('refuses a link that was changed, has run out or was not signed', function () {
    $other = User::factory()->create()->memberships()->first()?->organization_id ?? $this->seller->id;
    $changed = str_replace('/pay/'.$this->organization->id, '/pay/'.$other, $this->payUrl);

    $this->get($changed)->assertForbidden();
    $this->post($changed, payForm())->assertForbidden();
    $this->get('/subscription/pay/'.$this->organization->id)->assertForbidden();
    $this->post('/subscription/pay/'.$this->organization->id, payForm())->assertForbidden();

    $this->travel(61)->days();
    $this->get($this->payUrl)->assertForbidden();

    expect($this->razorpay->links)->toBe([]);
});

it('goes back to the form with what is wrong', function (array $changes, string $field) {
    $this->from($this->payUrl)->post($this->payUrl, payForm($changes))->assertRedirect($this->payUrl)->assertSessionHasErrors($field);

    expect($this->razorpay->calls)->toBe([]);
})->with([
    'no plan' => [['plan' => null], 'plan'],
    'an unknown plan' => [['plan' => 'gold:monthly'], 'plan'],
    'an unknown interval' => [['plan' => 'business:weekly'], 'plan'],
    'a plan that is not sold' => [['plan' => 'enterprise:monthly'], 'plan'],
    'a trial' => [['plan' => 'trial:monthly'], 'plan'],
    'no name' => [['name' => ''], 'name'],
    'a long address' => [['address' => str_repeat('a', 1001)], 'address'],
    'an unknown state' => [['state_code' => '50'], 'state_code'],
    'a wrong GSTIN' => [['tax_id' => '29AAGCB7383J1Z5'], 'tax_id'],
]);

it('says why there is nothing to pay for', function (Closure $change, string $text) {
    $change();

    $this->get($this->payUrl)->assertOk()->assertSee($text)->assertDontSee('Continue to payment');
})->with([
    'managed by the platform' => [fn () => app(SubscriptionManager::class)->activate(test()->organization, Plan::Business, null), 'The platform manages this subscription'],
    'the next period is paid for, and there is no larger plan' => [function () {
        $manager = app(SubscriptionManager::class);
        $manager->activate(test()->organization, Plan::Enterprise, BillingInterval::Monthly);
        $manager->renew(test()->organization);
    }, 'nothing to pay for now'],
]);

it('lets the owner of a suspended organization pay from the link in the email', function () {
    $owner = User::factory()->role(UserRole::Owner)->create();
    app(SubscriptionManager::class)->cancelNow($this->organization, 'Unpaid');
    $notice = Notification::sent($owner, SubscriptionNotice::class)->last();
    $mail = $notice->toMail($owner);

    expect($mail->actionText)->toBe('Pay online');
    $this->post($mail->actionUrl, payForm());
    $this->razorpay->pay('plink_1');
    $this->get(route('subscription.payment', ['reference' => SubscriptionPayment::query()->sole()->reference]))->assertSee('paid until 01 May 2027');

    expect($this->organization->fresh()->status)->toBe(OrganizationStatus::Active);
});

it('invites owners to pay only when that is asked of them and possible', function () {
    $owner = User::factory()->role(UserRole::Owner)->create();

    expect((new SubscriptionNotice($this->organization, 'Paid', 'Thanks'))->toMail($owner)->actionUrl)->toBeNull()
        ->and((new SubscriptionNotice($this->organization, 'Due', 'Please pay'))->askingToPay()->toMail($owner)->actionUrl)->toContain('/subscription/pay/');

    config(['fynnhub.payments.razorpay.key_id' => null]);

    expect((new SubscriptionNotice($this->organization, 'Due', 'Please pay'))->askingToPay()->toMail($owner)->actionUrl)->toBeNull();
});

it('asks the provider when the payer comes back, whatever the address says', function () {
    $this->post($this->payUrl, payForm());
    $url = route('subscription.payment', ['reference' => SubscriptionPayment::query()->sole()->reference]);

    $this->get($url.'?razorpay_payment_link_status=paid&razorpay_payment_id=pay_1')->assertOk()->assertSee('has not been confirmed yet')->assertSee('https://rzp.io/i/plink_1');
    expect($this->organization->fresh()->plan)->toBe(Plan::Trial);

    $this->razorpay->pay('plink_1');

    $this->get($url)->assertOk()->assertSee('the Business plan is paid until 01 May 2027');
    expect($this->organization->fresh()->plan)->toBe(Plan::Business);
});

it('tells the payer where the payment stands', function (SubscriptionPaymentStatus $status, string $text) {
    $payment = SubscriptionPayment::factory()->for($this->organization)->create(['status' => $status, 'period_end' => '2027-05-01 10:00:00', 'provider_checkout_id' => null]);

    $this->get(route('subscription.payment', ['reference' => $payment->reference]))->assertOk()->assertSee($text);
})->with([
    'needs attention' => [SubscriptionPaymentStatus::Attention, 'you do not need to pay again'],
    'settled by hand' => [SubscriptionPaymentStatus::Handled, 'our team has settled it'],
    'closed' => [SubscriptionPaymentStatus::Closed, 'nothing was paid on it'],
]);

it('still answers the payer while the provider does not', function () {
    $this->post($this->payUrl, payForm());
    $this->razorpay->isDown = true;

    $this->get(route('subscription.payment', ['reference' => SubscriptionPayment::query()->sole()->reference]))->assertOk()->assertSee('has not been confirmed yet');
    $this->get('/subscription/payments/01jqrzzzzzzzzzzzzzzzzzzzzz')->assertNotFound();
});

it('shows the invoice only through its signed link', function () {
    $this->post($this->payUrl, payForm());
    $payment = SubscriptionPayment::query()->sole();
    $signed = URL::temporarySignedRoute('subscription.invoice', now()->addHour(), ['reference' => $payment->reference]);
    $this->get($signed)->assertNotFound();

    $this->razorpay->pay('plink_1');
    app(SubscriptionPayments::class)->check($payment);

    $this->get($signed)->assertOk()->assertSee(['Tax invoice', 'FE/27-28/0001', 'FynnEdge Pvt Ltd', 'Sen & Sons Pvt Ltd', 'Business plan, monthly', 'IGST 18%']);
    $this->get(route('subscription.invoice', ['reference' => $payment->reference]))->assertForbidden();
});
