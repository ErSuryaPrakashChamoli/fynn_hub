<?php

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\Plan;
use App\Enums\SubscriptionPaymentStatus;
use App\Jobs\ProcessPaymentEvent;
use App\Models\Alert;
use App\Models\InboundMessage;
use App\Models\Invoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Intake\InboundReplayer;
use App\Services\Payments\PaymentProvider;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2027-04-01 10:00:00');
    sellSubscriptionsOnline();
    $this->razorpay = razorpay();
    $this->organization->update(['plan' => Plan::Trial]);
    $this->payment = SubscriptionPayment::factory()->for($this->organization)->create(['provider_checkout_id' => 'plink_1']);
    $this->razorpay->links['plink_1'] = ['id' => 'plink_1', 'amount' => 590000, 'amount_paid' => 0, 'currency' => 'INR', 'status' => 'created', 'payments' => null];
});

/**
 * @param  array<string, mixed>  $body
 */
function razorpayNotifies(array $body, string $eventId = 'evt_1', string $secret = 'webhook-secret'): TestResponse
{
    $content = json_encode($body);

    return test()->call('POST', '/api/webhooks/payments', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $content, $secret),
        'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
    ], content: $content);
}

it('settles the payment a signed notification is about', function () {
    $this->razorpay->pay('plink_1');

    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'))->assertOk();

    expect($this->payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($this->organization->fresh()->plan)->toBe(Plan::Business)
        ->and(InboundMessage::query()->withoutGlobalScopes()->sole())
        ->channel->toBe(InboundChannel::PaymentWebhook)
        ->external_id->toBe('razorpay:evt_1')
        ->event->toBe('payment_link.paid')
        ->organization_id->toBeNull()
        ->signature_valid->toBeTrue()
        ->status->toBe(InboundStatus::Processed)
        ->status_reason->toBe("Payment {$this->payment->reference}: paid.");
});

it('refuses a notification that the provider did not sign', function () {
    $this->razorpay->pay('plink_1');

    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'), secret: 'guessed')->assertForbidden();
    $this->postJson('/api/webhooks/payments', jsonFixture('razorpay/payment_link_paid'))->assertForbidden();

    expect($this->payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Open)
        ->and(InboundMessage::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($this->razorpay->calls)->toBe([]);
});

it('refuses every notification while no provider is chosen', function () {
    app()->offsetUnset(PaymentProvider::class);

    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'))->assertForbidden();
});

it('changes nothing when a notification comes again, under the same ID or another', function () {
    $this->razorpay->pay('plink_1');
    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'))->assertOk();
    $asked = count($this->razorpay->calls);

    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'))->assertOk();
    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'), 'evt_2')->assertOk();

    expect($this->razorpay->calls)->toHaveCount($asked)
        ->and($this->organization->subscription()->sole()->current_period_end->toDateTimeString())->toBe('2027-05-01 10:00:00')
        ->and(Invoice::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(InboundMessage::query()->withoutGlobalScopes()->count())->toBe(2);
});

it('follows up one notification once', function () {
    Queue::fake();
    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'));
    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'));
    Queue::assertPushed(ProcessPaymentEvent::class, 1);

    $message = InboundMessage::query()->withoutGlobalScopes()->sole();
    app()->call([new ProcessPaymentEvent($message->id), 'handle']);
    app()->call([new ProcessPaymentEvent($message->id), 'handle']);

    expect($message->fresh()->attempts)->toBe(1)
        ->and($this->razorpay->calls)->toHaveCount(1);
});

it('believes the provider\'s answer, not what the notification says', function () {
    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'))->assertOk();

    expect($this->payment->fresh()->status)->toBe(SubscriptionPaymentStatus::Open)
        ->and($this->organization->fresh()->plan)->toBe(Plan::Trial);
});

it('keeps none of the payer\'s details', function () {
    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'))->assertOk();

    expect(InboundMessage::query()->withoutGlobalScopes()->sole()->decodedBody())->toBe(['provider' => 'razorpay', 'event' => 'payment_link.paid', 'checkout_id' => 'plink_1', 'refunded_payment_id' => null, 'refunded_minor' => 0]);
});

it('records a refund', function () {
    $this->payment->update(['status' => SubscriptionPaymentStatus::Paid, 'provider_payment_id' => 'pay_1']);

    razorpayNotifies(jsonFixture('razorpay/refund_processed'))->assertOk();

    expect($this->payment->fresh()->refunded_amount)->toBe('1000.00')
        ->and(InboundMessage::query()->withoutGlobalScopes()->sole()->status_reason)->toBe('Refund recorded.');
});

it('notes what it does not follow and leaves it there', function (array $body, string $note) {
    razorpayNotifies($body)->assertOk();

    expect(InboundMessage::query()->withoutGlobalScopes()->sole())->status->toBe(InboundStatus::Processed)->status_reason->toBe($note)
        ->and($this->razorpay->calls)->toBe([]);
})->with([
    'another page of the same account' => [['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_other']]]], 'Nothing FLI follows.'],
    'another event' => [['event' => 'order.paid'], 'Nothing FLI follows.'],
    'a refund of another payment' => [['event' => 'refund.processed', 'payload' => ['payment' => ['entity' => ['id' => 'pay_other', 'amount_refunded' => 100]]]], 'Not a payment of a subscription.'],
]);

it('answers before it asks the provider', function () {
    Queue::fake();

    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'))->assertOk();

    expect($this->razorpay->calls)->toBe([]);
    Queue::assertPushedOn('sync', ProcessPaymentEvent::class);
});

it('keeps a notification it could not follow up, alerts the platform and follows it up when it is sent again or replayed', function (Closure $again) {
    Queue::fake();
    razorpayNotifies(jsonFixture('razorpay/payment_link_paid'));
    $message = InboundMessage::query()->withoutGlobalScopes()->sole();
    (new ProcessPaymentEvent($message->id))->failed(new RuntimeException('Razorpay could not answer now.'));

    expect($message->fresh())->status->toBe(InboundStatus::Failed)->status_reason->toBe('Processing failed: Razorpay could not answer now.')
        ->and(Alert::query()->withoutGlobalScopes()->sole())->key->toBe('payments.event_processing_failed')->organization_id->toBeNull();

    $again($message->fresh());

    Queue::assertPushed(ProcessPaymentEvent::class, 2);
})->with([
    'sent again' => [fn () => razorpayNotifies(jsonFixture('razorpay/payment_link_paid'))],
    'replayed' => [fn (InboundMessage $message) => app(InboundReplayer::class)->replay($message, User::factory()->platformAdmin()->create())],
]);
