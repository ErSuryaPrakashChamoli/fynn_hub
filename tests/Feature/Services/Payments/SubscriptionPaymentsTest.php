<?php

use App\Enums\AlertStatus;
use App\Enums\BillingInterval;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationStatus;
use App\Enums\PaymentMethod;
use App\Enums\Plan;
use App\Enums\SubscriptionPaymentPurpose;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\SuspensionReason;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\SubscriptionNotice;
use App\Services\Payments\PaymentProviderException;
use App\Services\Payments\SubscriptionCheckout;
use App\Services\Payments\SubscriptionPayments;
use App\Services\Platform\SubscriptionManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2027-04-01 10:00:00');
    $this->seller = sellSubscriptionsOnline();
    $this->razorpay = razorpay();
    $this->organization->update(['name' => 'Sen Finance', 'plan' => Plan::Trial, 'trial_ends_at' => now()->addDays(10)]);
    $this->owner = User::factory()->role(UserRole::Owner)->create();
    $this->admin = User::factory()->platformAdmin()->create();
    $this->payments = app(SubscriptionPayments::class);
    $this->manager = app(SubscriptionManager::class);
});

function openPage(Plan $plan = Plan::Business, BillingInterval $interval = BillingInterval::Monthly, ?string $gstin = '29AAGCB7383J1Z4', string $state = '29'): SubscriptionPayment
{
    return app(SubscriptionCheckout::class)->start(test()->organization, $plan, $interval, ['name' => 'Sen Finance Pvt Ltd', 'address' => '4 MG Road', 'tax_id' => $gstin, 'state_code' => $state]);
}

/**
 * Someone pays on the page, and FLI asks about it.
 */
function paidOn(SubscriptionPayment $payment, ?int $amount = null, string $method = 'upi', ?string $currency = null): SubscriptionPayment
{
    test()->razorpay->pay($payment->provider_checkout_id, $amount, $method, $currency);

    return test()->payments->check($payment);
}

/**
 * The only line of an invoice, which the selling organization can see.
 */
function soleLine(Invoice $invoice): InvoiceLine
{
    return TenantContext::run($invoice->organization_id, fn (): InvoiceLine => $invoice->lines()->sole());
}

function paymentAlert(): Alert
{
    return Alert::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
}

it('puts a trial on the plan that was paid for, and tells its owners', function () {
    $payment = paidOn(openPage());

    expect($payment)
        ->status->toBe(SubscriptionPaymentStatus::Paid)
        ->provider_payment_id->toBe('pay_for_plink_1')
        ->method->toBe('upi')
        ->received_amount->toBe('5900.00')
        ->period_start->toDateTimeString()->toBe('2027-04-01 10:00:00')
        ->period_end->toDateTimeString()->toBe('2027-05-01 10:00:00')
        ->and($this->organization->fresh())
        ->plan->toBe(Plan::Business)
        ->trial_ends_at->toBeNull()
        ->subscription->status->toBe(SubscriptionStatus::Active)
        ->subscription->billing_interval->toBe(BillingInterval::Monthly)
        ->and(Alert::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'subscription.paid')->sole())->organization_id->toBe($this->organization->id)->description->toBe('INR 5900.00 received for the Business plan');
    Notification::assertSentTo($this->owner, fn (SubscriptionNotice $notice): bool => $notice->headline === 'Your payment has arrived' && str_contains($notice->detail, 'Business plan is paid until 01 May 2027') && ! $notice->asksToPay);
});

it('counts one payment once, however often it is asked about', function () {
    $payment = paidOn(openPage());
    $again = $this->payments->check($payment->fresh());

    // As a notification that was read before the first one was settled.
    $stale = (new SubscriptionPayment)->forceFill([...$payment->getAttributes(), 'status' => 'open']);
    $stale->exists = true;
    $this->payments->check($stale);
    $this->payments->catchUp();

    expect($again->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($this->payments->invoice($stale)?->id)->toBe($payment->invoice_id)
        ->and($this->organization->subscription()->sole()->current_period_end->toDateTimeString())->toBe('2027-05-01 10:00:00')
        ->and(Invoice::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'subscription.paid')->count())->toBe(1);
    Notification::assertSentToTimes($this->owner, SubscriptionNotice::class, 1);
});

it('leaves an unpaid page open, and closes one that ran out', function () {
    $payment = openPage();

    expect($this->payments->check($payment)->status)->toBe(SubscriptionPaymentStatus::Open);

    $this->razorpay->expire($payment->provider_checkout_id);

    expect($this->payments->check($payment)->status)->toBe(SubscriptionPaymentStatus::Closed)
        ->and($this->organization->fresh()->plan)->toBe(Plan::Trial);
});

it('still counts a payment on a page that was closed meanwhile', function () {
    $payment = openPage();
    $payment->update(['status' => SubscriptionPaymentStatus::Closed]);

    expect(paidOn($payment)->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($this->organization->fresh()->plan)->toBe(Plan::Business);
});

it('settles a page that was paid just before it is closed', function () {
    $payment = openPage();
    $this->razorpay->pay($payment->provider_checkout_id);

    expect($this->payments->close($payment)->status)->toBe(SubscriptionPaymentStatus::Paid);
});

it('does not call a page closed when the provider did not close it', function (string $fault) {
    $payment = openPage();
    $this->razorpay->{$fault} = true;

    expect(fn () => $this->payments->close($payment))->toThrow(PaymentProviderException::class)
        ->and($payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Open);
})->with([
    'it does not answer at all' => 'isDown',
    'it answers, but cannot close the page' => 'failsToCancel',
]);

it('does not ask one provider about another one\'s page', function () {
    $payment = openPage();
    $payment->update(['provider' => 'another']);
    $this->razorpay->pay($payment->provider_checkout_id);
    $calls = count($this->razorpay->calls);

    expect($this->payments->check($payment)->status)->toBe(SubscriptionPaymentStatus::Open)
        ->and($this->razorpay->calls)->toHaveCount($calls);
});

it('adds the next period without a gap, for the interval paid for', function () {
    paidOn(openPage());
    $this->travelTo('2027-05-04 10:00:00');
    $this->artisan('fynnhub:subscriptions');

    $payment = paidOn(openPage(interval: BillingInterval::Yearly));

    expect($payment)
        ->purpose->toBe(SubscriptionPaymentPurpose::Renewal)
        ->amount->toBe('59000.00')
        ->period_start->toDateTimeString()->toBe('2027-05-01 10:00:00')
        ->period_end->toDateTimeString()->toBe('2028-05-01 10:00:00')
        ->and($this->organization->fresh()->subscription)
        ->status->toBe(SubscriptionStatus::Active)
        ->billing_interval->toBe(BillingInterval::Yearly);
});

it('keeps the larger plan until a smaller one paid for ahead begins', function () {
    paidOn(openPage(Plan::Agency));
    $this->manager->scheduleDowngrade($this->organization, Plan::Business);
    $payment = paidOn(openPage());

    expect($payment->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($this->organization->fresh())->plan->toBe(Plan::Agency)->subscription->next_plan_at->toDateTimeString()->toBe('2027-05-01 10:00:00')
        ->and(Alert::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('gives the smaller plan that was paid for, also when the owner kept the larger one meanwhile', function () {
    paidOn(openPage(Plan::Agency));
    $this->manager->scheduleDowngrade($this->organization, Plan::Business);
    $payment = openPage();
    $this->manager->keepPlan($this->organization);

    expect(paidOn($payment)->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($this->organization->fresh()->subscription)
        ->next_plan->toBe(Plan::Business)
        ->next_plan_at->toDateTimeString()->toBe('2027-05-01 10:00:00');
});

it('starts a larger plan at once and does not credit the old period twice', function () {
    $first = paidOn(openPage());
    $this->travelTo('2027-04-16 10:00:00');
    $upgrade = paidOn(openPage(Plan::Agency));

    expect($upgrade)
        ->status->toBe(SubscriptionPaymentStatus::Paid)
        ->credit->toBe('2500.00')
        ->amount->toBe('14750.00')
        ->period_start->toDateTimeString()->toBe('2027-04-16 10:00:00')
        ->period_end->toDateTimeString()->toBe('2027-05-16 10:00:00')
        ->and($first->fresh()->period_end->toDateTimeString())->toBe('2027-04-16 10:00:00')
        ->and($this->organization->fresh()->plan)->toBe(Plan::Agency)
        ->and(soleLine($upgrade->invoice)->description)->toBe(config('app.name').' Agency plan, monthly, 16 Apr 2027 to 16 May 2027, less INR 2500.00 for the unused part of the previous plan')
        ->and($upgrade->invoice)->subtotal->toBe('12500.00')->total->toBe('14750.00');
});

it('ends a period paid for ahead as well when a larger plan takes its place', function () {
    paidOn(openPage());
    $ahead = paidOn(openPage());
    $another = SubscriptionPayment::factory()->create(['status' => SubscriptionPaymentStatus::Paid, 'period_start' => '2027-05-01 10:00:00', 'period_end' => '2027-06-01 10:00:00']);
    $this->travelTo('2027-04-16 10:00:00');
    paidOn(openPage(Plan::Agency));

    expect($ahead->fresh())
        ->period_start->toDateTimeString()->toBe('2027-04-16 10:00:00')
        ->period_end->toDateTimeString()->toBe('2027-04-16 10:00:00')
        ->and($another->fresh())
        ->period_start->toDateTimeString()->toBe('2027-05-01 10:00:00')
        ->period_end->toDateTimeString()->toBe('2027-06-01 10:00:00');
});

it('brings back an organization that was suspended because it had not paid', function () {
    paidOn(openPage());
    $this->manager->cancelNow($this->organization, 'Unpaid');
    $this->travelTo('2027-09-01 10:00:00');

    expect(paidOn(openPage())->period_start->toDateTimeString())->toBe('2027-09-01 10:00:00')
        ->and($this->organization->fresh())->status->toBe(OrganizationStatus::Active)->subscription->status->toBe(SubscriptionStatus::Active);
});

it('starts again when the subscription ended before the payment for its next period arrived', function () {
    paidOn(openPage());
    $payment = openPage();
    $this->manager->cancelNow($this->organization, 'Unpaid');
    $this->travelTo('2027-05-20 10:00:00');

    expect(paidOn($payment))
        ->status->toBe(SubscriptionPaymentStatus::Paid)
        ->period_start->toDateTimeString()->toBe('2027-05-20 10:00:00');
});

it('goes on when the next period is paid for after the owner asked for an end', function () {
    paidOn(openPage());
    $payment = openPage();
    $this->manager->cancelAtPeriodEnd($this->organization);

    expect(paidOn($payment)->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($this->organization->fresh()->subscription)->cancel_at_period_end->toBeFalse()->current_period_end->toDateTimeString()->toBe('2027-06-01 10:00:00');
});

it('adds a period when the same first month was paid for twice', function () {
    $first = openPage();
    $second = SubscriptionPayment::factory()->for($this->organization)->create(['provider_checkout_id' => 'plink_2']);
    $this->razorpay->links['plink_2'] = [...$this->razorpay->links['plink_1'], 'id' => 'plink_2'];
    paidOn($first);

    expect(paidOn($second))->status->toBe(SubscriptionPaymentStatus::Paid)->period_end->toDateTimeString()->toBe('2027-06-01 10:00:00');
});

it('never drops money it cannot apply: the payment waits for the platform', function (Closure $change, string $problem) {
    $payment = openPage();
    $change($payment);
    $before = Subscription::query()->where('organization_id', $this->organization->id)->sole()->getAttributes();
    $payment = paidOn($payment);

    expect($payment)
        ->status->toBe(SubscriptionPaymentStatus::Attention)
        ->problem->toContain($problem)
        ->provider_payment_id->toBe('pay_for_plink_1')
        ->paid_at->not->toBeNull()
        ->period_end->toBeNull()
        ->and(Subscription::query()->where('organization_id', $this->organization->id)->sole()->getAttributes())->toBe($before)
        ->and(Invoice::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(paymentAlert())
        ->organization_id->toBeNull()
        ->severity->value->toBe('critical')
        ->title->toBe('Sen Finance paid, but its subscription has not changed')
        ->message->toContain('INR 5900.00')->toContain($problem);
    Notification::assertNotSentTo($this->owner, SubscriptionNotice::class);
})->with([
    'suspended by the platform' => [fn () => test()->organization->update(['status' => 'suspended', 'suspension_reason' => SuspensionReason::Platform]), 'has suspended this organization'],
    'managed by the platform by now' => [fn () => test()->manager->activate(test()->organization, Plan::Agency, null), 'manages this subscription'],
    'on another plan by now' => [fn () => test()->manager->activate(test()->organization, Plan::Agency, BillingInterval::Monthly), 'on the Agency plan by now'],
    'outgrew the plan' => [fn () => User::factory()->count(15)->admin()->create(), 'too small'],
]);

it('does not apply another amount or currency than asked for', function (?int $amount, ?string $currency, string $problem) {
    $payment = paidOn(openPage(), $amount, currency: $currency);

    expect($payment)->status->toBe(SubscriptionPaymentStatus::Attention)->problem->toBe($problem)
        ->and(fn () => $this->payments->apply($payment, $this->admin))->toThrow(ValidationException::class, 'Another amount')
        ->and($this->organization->fresh()->plan)->toBe(Plan::Trial);
})->with([
    'less' => [589999, null, 'INR 5899.99 arrived instead of INR 5900.00.'],
    'more' => [590001, null, 'INR 5900.01 arrived instead of INR 5900.00.'],
    'another currency' => [590000, 'USD', 'USD 5900.00 arrived instead of INR 5900.00.'],
]);

it('refuses a larger plan priced for a subscription that has changed since', function (Closure $change) {
    paidOn(openPage());
    $this->travelTo('2027-04-16 10:00:00');
    $payment = openPage(Plan::Agency);
    $change();

    expect(paidOn($payment))->status->toBe(SubscriptionPaymentStatus::Attention)->problem->toContain('changed after this larger plan was priced');
})->with([
    'renewed meanwhile' => [fn () => test()->manager->renew(test()->organization)],
    'ended meanwhile' => [fn () => test()->manager->cancelNow(test()->organization)],
    'already on that plan' => [fn () => test()->organization->update(['plan' => Plan::Agency])],
]);

it('leaves the planned end in place when the payment cannot be applied', function () {
    paidOn(openPage());
    $payment = openPage(Plan::Agency);
    $this->manager->renew($this->organization);
    $this->manager->cancelAtPeriodEnd($this->organization);

    expect(paidOn($payment)->status)->toBe(SubscriptionPaymentStatus::Attention)
        ->and($this->organization->fresh()->subscription->cancel_at_period_end)->toBeTrue()
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'subscription.resumed')->count())->toBe(0);
});

it('takes a larger plan that was paid for just after the period ran out', function () {
    paidOn(openPage());
    $this->travelTo('2027-05-01 09:00:00');
    $payment = openPage(Plan::Agency);
    $this->travelTo('2027-05-01 10:30:00');
    $this->artisan('fynnhub:subscriptions');

    expect($this->organization->subscription()->sole()->status)->toBe(SubscriptionStatus::PastDue)
        ->and(paidOn($payment)->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($this->organization->fresh()->plan)->toBe(Plan::Agency);
});

it('applies a waiting payment once the platform has put right what kept it', function () {
    $payment = openPage();
    $this->organization->update(['status' => 'suspended', 'suspension_reason' => SuspensionReason::Platform]);
    $payment = paidOn($payment);

    expect(fn () => $this->payments->apply($payment, $this->admin))->toThrow(ValidationException::class, 'has suspended')
        ->and($payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Attention);

    $this->manager->reinstate($this->organization, $this->admin);

    expect($this->payments->apply($payment, $this->admin))
        ->status->toBe(SubscriptionPaymentStatus::Paid)
        ->problem->toBeNull()
        ->invoice_id->not->toBeNull()
        ->and($this->organization->fresh()->plan)->toBe(Plan::Business)
        ->and(paymentAlert()->status)->toBe(AlertStatus::Resolved)
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'subscription.paid')->sole()->user_id)->toBe($this->admin->id)
        ->and(fn () => $this->payments->apply($payment, $this->admin))->toThrow(ValidationException::class, 'does not need attention');
});

it('closes a waiting payment the platform settled by hand, with what was done', function () {
    $payment = paidOn(openPage(), 100);
    $payment = $this->payments->handled($payment, 'Returned in full', $this->admin);

    expect($payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Handled)
        ->and(paymentAlert()->status)->toBe(AlertStatus::Resolved)
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'subscription.payment_handled')->sole())->organization_id->toBe($this->organization->id)->user_id->toBe($this->admin->id)->properties->toMatchArray(['note' => 'Returned in full'])
        ->and(fn () => $this->payments->handled($payment, 'Again', $this->admin))->toThrow(ValidationException::class);

    expect($this->payments->catchUp())->toBe(['settled' => 0, 'failed' => 0])
        ->and(Invoice::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Alert::query()->withoutGlobalScopes()->where('status', AlertStatus::Open)->count())->toBe(0);
});

it('invoices the payment from the selling organization, paid in full', function (string $gstin, string $state, array $breakdown) {
    $payment = paidOn(openPage(gstin: $gstin, state: $state), method: 'netbanking');
    $invoice = $payment->invoice;
    $client = Workspace::query()->withoutGlobalScopes()->find($invoice->workspace_id);

    expect($invoice)
        ->organization_id->toBe($this->seller->id)
        ->number->toBe('FE/27-28/0001')
        ->status->toBe(InvoiceStatus::Paid)
        ->currency->toBe('INR')
        ->subtotal->toBe('5000.00')
        ->total->toBe('5900.00')
        ->place_of_supply->toBe($state)
        ->tax_breakdown->toBe($breakdown)
        ->buyer->toMatchArray(['name' => 'Sen Finance Pvt Ltd', 'address' => '4 MG Road', 'tax_id' => $gstin])
        ->seller->toMatchArray(['name' => 'FynnEdge Pvt Ltd', 'tax_id' => '27AAPFU0939F1ZV'])
        ->and(soleLine($invoice))->description->toBe(config('app.name').' Business plan, monthly, 01 Apr 2027 to 01 May 2027')->sac_code->toBe('998314')
        ->and(DB::table('invoice_payments')->sole())->method->toBe(PaymentMethod::BankTransfer->value)->reference->toBe('pay_for_plink_1')->organization_id->toBe($this->seller->id)
        ->and($client)->organization_id->toBe($this->seller->id)->name->toBe('Sen Finance')
        ->and(Subscription::query()->where('organization_id', $this->organization->id)->sole()->billing_workspace_id)->toBe($client->id);
})->with([
    'another state' => ['29AAGCB7383J1Z4', '29', [['label' => 'IGST', 'rate' => 18, 'amount' => '900.00']]],
    'the seller\'s state' => ['27AAPFU0939F1ZV', '27', [['label' => 'CGST', 'rate' => 9, 'amount' => '450.00'], ['label' => 'SGST', 'rate' => 9, 'amount' => '450.00']]],
]);

it('supplies a buyer without a GSTIN in the state it gave', function () {
    expect(paidOn(openPage(gstin: null))->invoice)->place_of_supply->toBe('29')->buyer->tax_id->toBeNull();
});

it('invoices every later payment to the same client, with the newest details', function () {
    paidOn(openPage());
    $payment = paidOn(openPage(gstin: null, state: '27'));
    $client = Workspace::query()->withoutGlobalScopes()->where('organization_id', $this->seller->id)->where('is_default', false)->sole();

    expect($payment->invoice)->workspace_id->toBe($client->id)->number->toBe('FE/27-28/0002')->buyer->tax_id->toBeNull()
        ->and($client->tax_id)->toBeNull();
});

it('keeps the subscription paid when the invoice fails, and makes it later', function () {
    $payment = openPage();
    $settings = $this->seller->settings;
    $this->seller->update(['settings' => ['billing' => [...$settings['billing'], 'address' => '']]]);
    $payment = paidOn($payment);

    expect($payment)->status->toBe(SubscriptionPaymentStatus::Paid)->invoice_id->toBeNull()
        ->and($this->organization->fresh()->plan)->toBe(Plan::Business)
        ->and(paymentAlert())->severity->value->toBe('critical')->title->toBe('No invoice yet for Sen Finance\'s payment')->message->toContain('Complete your billing settings first: address')
        ->and($this->payments->catchUp()['failed'])->toBe(1);

    $this->seller->update(['settings' => $settings]);

    expect($this->payments->catchUp()['failed'])->toBe(0)
        ->and($payment->fresh()->invoice->status)->toBe(InvoiceStatus::Paid)
        ->and(paymentAlert()->status)->toBe(AlertStatus::Resolved);
});

it('does not issue an invoice over another sum than was paid', function () {
    $payment = openPage();
    $this->seller->update(['settings' => ['billing' => [...$this->seller->settings['billing'], 'default_tax_rate' => 12]]]);

    expect(paidOn($payment)->invoice_id)->toBeNull()
        ->and(Invoice::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('invoice_sequences')->count())->toBe(0)
        ->and(paymentAlert()->message)->toContain('5600.00, not the 5900.00');
});

it('settles every open page on its schedule, also of a suspended organization', function () {
    $payment = openPage();
    $this->manager->cancelNow($this->organization, 'Unpaid');
    $this->razorpay->pay($payment->provider_checkout_id);

    $this->artisan('fynnhub:subscription-payments')->expectsOutputToContain('1 payment page(s) settled, 0 failure(s).')->assertSuccessful();

    expect($this->organization->fresh()->status)->toBe(OrganizationStatus::Active);
});

it('asks about the other pages when one fails, and says so', function () {
    $broken = SubscriptionPayment::factory()->create(['provider_checkout_id' => 'plink_unknown']);
    $payment = openPage();
    $this->razorpay->pay($payment->provider_checkout_id);

    $this->artisan('fynnhub:subscription-payments')->assertFailed();

    expect($payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($broken->fresh()->status)->toBe(SubscriptionPaymentStatus::Open);
});

it('records returned money once and leaves the subscription to the platform', function () {
    $payment = paidOn(openPage());

    expect($this->payments->refunded('razorpay', 'pay_for_plink_1', 100000))->toBeTrue()
        ->and($payment->fresh()->refunded_amount)->toBe('1000.00')
        ->and(paymentAlert())->title->toBe('Refund to Sen Finance')->message->toContain('INR 1000.00 of INR 5900.00')->toContain('FE/27-28/0001')
        ->and($this->organization->fresh()->plan)->toBe(Plan::Business);

    // Again, and an earlier notification that comes late.
    $this->payments->refunded('razorpay', 'pay_for_plink_1', 100000);
    $this->payments->refunded('razorpay', 'pay_for_plink_1', 50000);

    expect($payment->fresh()->refunded_amount)->toBe('1000.00')
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'subscription.payment_refunded')->count())->toBe(1);

    $this->payments->refunded('razorpay', 'pay_for_plink_1', 590000);

    expect($payment->fresh()->refunded_amount)->toBe('5900.00')
        ->and($this->payments->refunded('razorpay', 'pay_unknown', 100))->toBeFalse()
        ->and($this->payments->refunded('another', 'pay_for_plink_1', 590000))->toBeFalse();
});

it('keeps paid payments when it clears out pages nobody paid on', function () {
    $paid = paidOn(openPage());
    $closed = SubscriptionPayment::factory()->create(['status' => SubscriptionPaymentStatus::Closed]);
    $this->travel(89)->days();
    $recent = SubscriptionPayment::factory()->create(['status' => SubscriptionPaymentStatus::Closed]);
    $this->artisan('fynnhub:prune');
    expect($closed->fresh())->not->toBeNull();

    $this->travel(2)->days();
    $this->artisan('fynnhub:prune')->expectsOutputToContain('1 payment page(s) nobody paid on');

    expect($closed->fresh())->toBeNull()->and($recent->fresh())->not->toBeNull()->and($paid->fresh())->not->toBeNull();
});

it('lists what is missing before anybody can pay', function () {
    expect($this->payments->missing())->toBe([]);

    config(['fynnhub.payments.razorpay.key_id' => null]);
    $this->seller->update(['settings' => []]);
    PlanPrice::query()->delete();

    expect($this->payments->missing())->toBe(['the payment provider\'s keys', 'address in FynnEdge\'s billing settings', 'a price for a plan'])
        ->and($this->payments->isReady())->toBeFalse();
});
