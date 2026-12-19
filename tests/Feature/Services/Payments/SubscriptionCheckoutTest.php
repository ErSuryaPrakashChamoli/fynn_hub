<?php

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\SubscriptionPaymentPurpose;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SuspensionReason;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\PlanPrice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Payments\PaymentProvider;
use App\Services\Payments\PlanOffer;
use App\Services\Payments\SubscriptionCheckout;
use App\Services\Payments\SubscriptionPayments;
use App\Services\Platform\SubscriptionManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2027-04-01 10:00:00');
    $this->seller = sellSubscriptionsOnline();
    $this->razorpay = razorpay();
    $this->organization->update(['plan' => Plan::Trial, 'trial_ends_at' => now()->addDays(10)]);
    $this->owner = User::factory()->role(UserRole::Owner)->create();
    $this->checkout = app(SubscriptionCheckout::class);
    $this->manager = app(SubscriptionManager::class);
});

/**
 * @param  array<string, ?string>  $changes
 * @return array<string, ?string>
 */
function invoiceDetails(array $changes = []): array
{
    return ['name' => 'Sen Finance Pvt Ltd', 'address' => '4 MG Road, Bengaluru', 'tax_id' => '29AAGCB7383J1Z4', 'state_code' => '29', ...$changes];
}

/**
 * The test's organization pays online for a plan now.
 */
function payOnlineFor(Plan $plan, BillingInterval $interval = BillingInterval::Monthly): SubscriptionPayment
{
    $payment = test()->checkout->start(test()->organization, $plan, $interval, invoiceDetails(), test()->owner);
    test()->razorpay->pay($payment->provider_checkout_id);

    return app(SubscriptionPayments::class)->check($payment);
}

/**
 * @return array<string, array{0: SubscriptionPaymentPurpose, 1: int, 2: int}> purpose, credit and total by plan and interval
 */
function offeredNow(): array
{
    return collect(test()->checkout->offers(test()->organization->fresh()))
        ->mapWithKeys(fn (PlanOffer $offer): array => [$offer->key() => [$offer->purpose, $offer->credit, $offer->total()]])
        ->all();
}

it('offers every priced plan to an organization on trial, with the seller\'s tax', function () {
    expect(offeredNow())->toBe([
        'business:monthly' => [SubscriptionPaymentPurpose::Start, 0, 590000],
        'business:yearly' => [SubscriptionPaymentPurpose::Start, 0, 5900000],
        'agency:monthly' => [SubscriptionPaymentPurpose::Start, 0, 1770000],
        'agency:yearly' => [SubscriptionPaymentPurpose::Start, 0, 17700000],
    ]);
});

it('says why a plan does not fit, and does not take money for it', function () {
    User::factory()->count(15)->admin()->create();

    expect(collect($this->checkout->offers($this->organization))->first())
        ->plan->toBe(Plan::Business)
        ->problems->toBe(['You have 16 members and open invitations; it allows 15.'])
        ->and(fn () => $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails()))->toThrow(ValidationException::class, 'cannot be taken now. You have 16 members')
        ->and($this->razorpay->links)->toBe([])
        ->and(SubscriptionPayment::query()->count())->toBe(0);
});

it('sells the next period and larger plans during a paid one, and no smaller plan', function () {
    payOnlineFor(Plan::Business);
    // What another customer paid for is not credited here.
    SubscriptionPayment::factory()->create(['status' => SubscriptionPaymentStatus::Paid, 'period_start' => now(), 'period_end' => now()->addMonth()]);
    $this->travelTo('2027-04-16 10:00:00');

    // Half of the 30 days are left: half of 5,000 is taken off the larger plan's price.
    expect(offeredNow())->toBe([
        'business:monthly' => [SubscriptionPaymentPurpose::Renewal, 0, 590000],
        'business:yearly' => [SubscriptionPaymentPurpose::Renewal, 0, 5900000],
        'agency:monthly' => [SubscriptionPaymentPurpose::Upgrade, 250000, 1475000],
        'agency:yearly' => [SubscriptionPaymentPurpose::Upgrade, 250000, 17405000],
    ]);

    payOnlineFor(Plan::Agency);

    expect(array_keys(offeredNow()))->toBe(['agency:monthly', 'agency:yearly']);
});

it('sells one period ahead and credits it as well when a larger plan is taken', function () {
    payOnlineFor(Plan::Business);
    payOnlineFor(Plan::Business);
    $this->travelTo('2027-04-16 10:00:00');

    // Half of April's period and all of May's.
    expect(offeredNow())->toBe([
        'agency:monthly' => [SubscriptionPaymentPurpose::Upgrade, 750000, 885000],
        'agency:yearly' => [SubscriptionPaymentPurpose::Upgrade, 750000, 16815000],
    ]);
});

it('gives no link once nothing is left to pay for', function () {
    $readBefore = Organization::query()->with('subscription')->findOrFail($this->organization->id);
    payOnlineFor(Plan::Agency);
    expect($this->checkout->payUrl($this->organization))->not->toBeNull();

    payOnlineFor(Plan::Agency);

    expect($this->checkout->payUrl($this->organization))->toBeNull()
        ->and($this->checkout->payUrl($readBefore))->toBeNull();
});

it('offers the planned smaller plan for the next period instead of the current one', function () {
    payOnlineFor(Plan::Agency);
    $this->manager->scheduleDowngrade($this->organization, Plan::Business);

    expect(array_keys(offeredNow()))->toBe(['business:monthly', 'business:yearly']);
});

it('offers any plan for the next period once the last one has run out', function () {
    payOnlineFor(Plan::Agency);
    $this->travelTo('2027-05-03 10:00:00');
    $this->artisan('fynnhub:subscriptions');

    expect(collect(offeredNow())->map(fn (array $offer): SubscriptionPaymentPurpose => $offer[0])->unique()->all())->toBe(['business:monthly' => SubscriptionPaymentPurpose::Renewal])
        ->and(offeredNow())->toHaveCount(4);
});

it('leaves a larger plan to the platform when the paid period was recorded or settled by hand, paid for in another currency or given back', function (Closure $change) {
    payOnlineFor(Plan::Business);
    $change();

    expect(array_keys(offeredNow()))->not->toContain('agency:monthly')->not->toContain('agency:yearly');
})->with([
    'recorded by hand' => [fn () => SubscriptionPayment::query()->delete()],
    'a period by hand after it' => [fn () => test()->manager->renew(test()->organization)],
    'another currency' => [fn () => SubscriptionPayment::query()->update(['currency' => 'USD'])],
    'settled by hand' => [fn () => SubscriptionPayment::query()->update(['status' => SubscriptionPaymentStatus::Handled])],
    'money given back' => [fn () => SubscriptionPayment::query()->update(['refunded_amount' => 1])],
]);

it('does not sell a larger plan for less than what is left of the paid period', function () {
    payOnlineFor(Plan::Business, BillingInterval::Yearly);

    $offer = collect($this->checkout->offers($this->organization->fresh()))->first(fn (PlanOffer $offer): bool => $offer->key() === 'agency:monthly');

    expect($offer->problems)->toHaveCount(1)->each->toContain('worth more than this')
        ->and(fn () => $this->checkout->start($this->organization, Plan::Agency, BillingInterval::Monthly, invoiceDetails()))->toThrow(ValidationException::class, 'worth more than this');
});

it('says why nothing can be paid for online', function (Closure $change, string $reason) {
    $change();

    expect($this->checkout->refusal($this->organization->fresh()))->toContain($reason)
        ->and($this->checkout->offers($this->organization->fresh()))->toBe([])
        ->and($this->checkout->payUrl($this->organization))->toBeNull()
        ->and(fn () => $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails()))->toThrow(ValidationException::class, $reason);
})->with([
    'no provider' => [fn () => app()->offsetUnset(PaymentProvider::class), 'not available'],
    'no keys' => [fn () => config(['fynnhub.payments.razorpay.key_secret' => null]), 'not available'],
    'no prices' => [fn () => PlanPrice::query()->delete(), 'not available'],
    'a seller that cannot invoice' => [fn () => test()->seller->update(['settings' => []]), 'not available'],
    'a suspended seller' => [fn () => test()->seller->update(['status' => 'suspended']), 'not available'],
    'the seller itself' => [fn () => config(['fynnhub.payments.seller' => test()->organization->slug]) ?? test()->organization->update(['settings' => test()->seller->settings]), 'it does not pay for it'],
    'suspended by the platform' => [fn () => test()->organization->update(['status' => 'suspended', 'suspension_reason' => SuspensionReason::Platform]), 'has suspended this organization'],
    'managed by the platform' => [fn () => test()->manager->activate(test()->organization, Plan::Business, null), 'manages this subscription'],
    'set to end' => [fn () => payOnlineFor(Plan::Business) && test()->manager->cancelAtPeriodEnd(test()->organization), 'set to end'],
]);

it('sells to an organization that was suspended because it had not paid', function () {
    $this->manager->cancelNow($this->organization, 'Unpaid');

    expect(offeredNow())->toHaveCount(4)
        ->and($this->checkout->payUrl($this->organization))->toContain('/subscription/pay/'.$this->organization->id);
});

it('opens a page for exactly what was offered, and keeps who is invoiced', function () {
    $payment = $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails(['name' => ' Sen Finance Pvt Ltd ', 'tax_id' => ' 29aagcb7383j1z4 ']), $this->owner);

    expect($payment)
        ->status->toBe(SubscriptionPaymentStatus::Open)
        ->purpose->toBe(SubscriptionPaymentPurpose::Start)
        ->price->toBe('5000.00')
        ->credit->toBe('0.00')
        ->tax->toBe('900.00')
        ->amount->toBe('5900.00')
        ->buyer->toBe(invoiceDetails())
        ->checkout_url->toBe('https://rzp.io/i/plink_1')
        ->created_by_user_id->toBe($this->owner->id)
        ->expires_at->toDateTimeString()->toBe('2027-04-02 10:00:00')
        ->and($this->razorpay->links['plink_1'])
        ->amount->toBe(590000)
        ->reference_id->toBe($payment->reference)
        ->description->toBe(config('app.name').' Business plan, monthly')
        ->callback_url->toBe(route('subscription.payment', ['reference' => $payment->reference]))
        ->expire_by->toBe(now()->addDay()->getTimestamp())
        ->and($this->checkout->buyer($this->organization->fresh()))->toBe(invoiceDetails())
        ->and($this->organization->fresh()->plan)->toBe(Plan::Trial)
        ->and(AuditLog::query()->where('action', 'subscription.payment_opened')->sole())->organization_id->toBe($this->organization->id)->user_id->toBe($this->owner->id);
});

it('starts from the organization\'s billing settings when it has not paid before', function () {
    $this->organization->update(['settings' => ['billing' => ['legal_name' => 'Own Name Ltd', 'address' => 'Own address', 'tax_id' => '27AAPFU0939F1ZV', 'state_code' => '27', 'tax_mode' => 'gst']]]);

    expect($this->checkout->buyer($this->organization))->toBe(['name' => 'Own Name Ltd', 'address' => 'Own address', 'tax_id' => '27AAPFU0939F1ZV', 'state_code' => '27']);
});

it('checks who is invoiced before anything is opened', function (array $changes, string $field, string $problem) {
    try {
        $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails($changes));
        $this->fail('It was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors()[$field][0] ?? null)->toContain($problem);
    }

    expect($this->razorpay->calls)->toBe([]);
})->with([
    'no name' => [['name' => '  '], 'name', 'Enter the name'],
    'no address' => [['address' => null], 'address', 'Enter the name and address'],
    'no state' => [['state_code' => null], 'state_code', 'Choose your state'],
    'a mistyped GSTIN' => [['tax_id' => '29AAGCB7383J1Z5'], 'tax_id', 'valid 15-character GSTIN'],
    'a GSTIN of another state' => [['state_code' => '27'], 'state_code', 'registered in Karnataka'],
]);

it('takes a buyer without a GSTIN, and a foreign tax ID from abroad', function (array $changes) {
    expect($this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails($changes))->buyer)->toBe(invoiceDetails($changes));
})->with([
    'no GSTIN' => [['tax_id' => null]],
    'abroad' => [['tax_id' => 'GB123456789', 'state_code' => '96']],
]);

it('closes an earlier page before it opens another', function () {
    $anotherCustomers = SubscriptionPayment::factory()->create();
    $first = $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails());
    $second = $this->checkout->start($this->organization, Plan::Agency, BillingInterval::Monthly, invoiceDetails());

    expect($first->fresh()->status)->toBe(SubscriptionPaymentStatus::Closed)
        ->and($anotherCustomers->fresh()->status)->toBe(SubscriptionPaymentStatus::Open)
        ->and($second->status)->toBe(SubscriptionPaymentStatus::Open)
        ->and(array_column($this->razorpay->links, 'status', 'id'))->toBe(['plink_1' => 'cancelled', 'plink_2' => 'created']);
});

it('counts an earlier page that was paid meanwhile instead of opening another', function () {
    $first = $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails());
    $this->razorpay->pay($first->provider_checkout_id);

    expect(fn () => $this->checkout->start($this->organization, Plan::Agency, BillingInterval::Monthly, invoiceDetails()))->toThrow(ValidationException::class, 'earlier payment has arrived')
        ->and($first->fresh()->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($this->razorpay->links)->toHaveCount(1);
});

it('opens nothing while it cannot tell whether the earlier page was paid', function () {
    $first = $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails());
    $this->razorpay->isDown = true;

    expect(fn () => $this->checkout->start($this->organization, Plan::Agency, BillingInterval::Monthly, invoiceDetails()))->toThrow(ValidationException::class, 'does not answer')
        ->and($first->fresh()->status)->toBe(SubscriptionPaymentStatus::Open)
        ->and(SubscriptionPayment::query()->count())->toBe(1);
});

it('keeps a page that could not be opened as closed, with why', function () {
    $this->razorpay->isDown = true;

    expect(fn () => $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails()))->toThrow(ValidationException::class, 'could not be opened')
        ->and(SubscriptionPayment::query()->sole())->status->toBe(SubscriptionPaymentStatus::Closed)->problem->toContain('502');
});

it('opens one page at a time for an organization', function () {
    Sleep::fake(syncWithCarbon: true);
    Cache::lock('subscription-checkout:'.$this->organization->id, 60)->get();

    expect(fn () => $this->checkout->start($this->organization, Plan::Business, BillingInterval::Monthly, invoiceDetails()))->toThrow(ValidationException::class, 'already being opened')
        ->and($this->razorpay->calls)->toBe([]);
});
