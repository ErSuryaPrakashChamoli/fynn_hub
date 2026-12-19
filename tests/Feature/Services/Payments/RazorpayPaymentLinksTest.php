<?php

use App\Enums\Integration;
use App\Models\HttpCallLog;
use App\Services\Payments\PaymentProviderException;
use App\Services\Payments\PaymentRequest;
use App\Services\Payments\RazorpayPaymentLinks;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['fynnhub.payments.razorpay' => ['url' => 'https://api.razorpay.com/v1', 'key_id' => 'rzp_test_key', 'key_secret' => 'key-secret', 'webhook_secret' => 'webhook-secret', 'timeout_seconds' => 20]]);
    $this->razorpay = app(RazorpayPaymentLinks::class);
    $this->request = new PaymentRequest('01JFREFERENCE', 590000, 'INR', 'FLI Business plan, monthly', 'https://fli.example.test/subscription/payments/01JFREFERENCE', CarbonImmutable::parse('2027-04-02 10:00:00'));
});

/**
 * A notification as Razorpay sends it, signed with the given secret.
 *
 * @param  array<string, mixed>  $body
 */
function razorpayNotification(array $body, string $secret = 'webhook-secret', ?string $eventId = 'evt_1'): Request
{
    $content = json_encode($body);
    $request = Request::create('/api/webhooks/payments', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);
    $request->headers->set('X-Razorpay-Signature', hash_hmac('sha256', $content, $secret));

    if ($eventId !== null) {
        $request->headers->set('x-razorpay-event-id', $eventId);
    }

    return $request;
}

it('opens a page for the whole amount, without telling Razorpay who pays', function () {
    Http::fake(['api.razorpay.com/v1/payment_links' => Http::response(['id' => 'plink_1', 'short_url' => 'https://rzp.io/i/abc', 'status' => 'created'])]);

    $page = $this->razorpay->open($this->request);

    expect($page)->id->toBe('plink_1')->url->toBe('https://rzp.io/i/abc')
        ->and(HttpCallLog::query()->sole())->integration->toBe(Integration::Payments)->operation->toBe('payment_link_create')->successful->toBeTrue();
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_key:key-secret'))
        && $request->data() === [
            'amount' => 590000,
            'currency' => 'INR',
            'accept_partial' => false,
            'reference_id' => '01JFREFERENCE',
            'description' => 'FLI Business plan, monthly',
            'expire_by' => 1806660000,
            'notify' => ['sms' => false, 'email' => false],
            'reminder_enable' => false,
            'callback_url' => 'https://fli.example.test/subscription/payments/01JFREFERENCE',
            'callback_method' => 'get',
        ]);
});

it('takes only an answer with a page that can be opened safely', function (array $answer) {
    Http::fake(['*' => Http::response($answer)]);

    expect(fn () => $this->razorpay->open($this->request))->toThrow(PaymentProviderException::class, 'did not return a payment page');
})->with([
    'no ID' => [['short_url' => 'https://rzp.io/i/abc']],
    'an empty ID' => [['id' => '', 'short_url' => 'https://rzp.io/i/abc']],
    'no address' => [['id' => 'plink_1']],
    'another kind of address' => [['id' => 'plink_1', 'short_url' => 'javascript:alert(1)']],
]);

it('reads where a page stands', function (array $link, bool $isPaid, bool $isClosed) {
    Http::fake(['api.razorpay.com/v1/payment_links/plink_1' => Http::response(['id' => 'plink_1', 'amount' => 590000, 'currency' => 'INR', ...$link])]);

    expect($this->razorpay->state('plink_1'))->isPaid->toBe($isPaid)->isClosed->toBe($isClosed);
})->with([
    'open' => [['status' => 'created', 'amount_paid' => 0, 'payments' => null], false, false],
    'expired' => [['status' => 'expired', 'amount_paid' => 0, 'payments' => null], false, true],
    'cancelled' => [['status' => 'cancelled', 'amount_paid' => 0, 'payments' => []], false, true],
]);

it('reads what was paid, how and when', function () {
    Http::fake(['*' => Http::response(['status' => 'paid', 'amount' => 590000, 'amount_paid' => 590000, 'currency' => 'inr', 'payments' => [
        ['payment_id' => 'pay_failed', 'status' => 'failed', 'method' => 'card', 'amount' => 590000, 'created_at' => 1806570000],
        ['payment_id' => 'pay_1', 'status' => 'captured', 'method' => 'upi', 'amount' => 590000, 'created_at' => 1806573600],
    ]])]);

    $state = $this->razorpay->state('plink_1');

    expect($state)->isPaid->toBeTrue()->paymentId->toBe('pay_1')->amountMinor->toBe(590000)->currency->toBe('INR')->method->toBe('upi')
        ->and($state->paidAt->toDateTimeString())->toBe('2027-04-01 10:00:00');
});

it('does not take an answer it cannot read for a payment', function (array $answer, string $problem) {
    Http::fake(['*' => Http::response($answer)]);

    expect(fn () => $this->razorpay->state('plink_1'))->toThrow(PaymentProviderException::class, $problem);
})->with([
    'an unknown status' => [['status' => 'sleeping'], 'did not say where the payment stands'],
    'paid without a payment' => [['status' => 'paid', 'amount_paid' => 590000, 'currency' => 'INR', 'payments' => null], 'not with which payment'],
    'paid without an amount' => [['status' => 'paid', 'currency' => 'INR', 'payments' => [['payment_id' => 'pay_1', 'status' => 'captured']]], 'not with which payment'],
    'paid without a currency' => [['status' => 'paid', 'amount_paid' => 590000, 'payments' => [['payment_id' => 'pay_1', 'status' => 'captured']]], 'not with which payment'],
]);

it('closes a page', function () {
    Http::fake(['api.razorpay.com/v1/payment_links/plink_1/cancel' => Http::response(['id' => 'plink_1', 'status' => 'cancelled'])]);

    $this->razorpay->cancel('plink_1');

    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST');
});

it('says why Razorpay did not do it, without the keys', function (int $status, string $problem) {
    Http::fake(['*' => Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => 'The reason']], $status)]);

    expect(fn () => $this->razorpay->cancel('plink_1'))->toThrow(PaymentProviderException::class, $problem)
        ->and(HttpCallLog::query()->sole())->successful->toBeFalse()->status_code->toBe($status)->error->toContain('The reason')->not->toContain('key-secret');
})->with([
    'wrong keys' => [401, 'Check FLI_RAZORPAY_KEY_ID'],
    'too many requests' => [429, 'could not answer now'],
    'an outage' => [502, 'could not answer now'],
    'a refusal' => [400, 'refused the request (400: The reason)'],
]);

it('says when Razorpay cannot be reached', function () {
    Http::fake(fn () => throw new ConnectionException('Operation timed out'));

    expect(fn () => $this->razorpay->state('plink_1'))->toThrow(PaymentProviderException::class, 'could not be reached (Operation timed out)')
        ->and(HttpCallLog::query()->sole()->successful)->toBeFalse();
});

it('believes only notifications signed with the webhook\'s secret', function () {
    $signed = razorpayNotification(['event' => 'payment_link.paid']);
    $changed = Request::create('/api/webhooks/payments', 'POST', content: '{"event":"refund.processed"}');
    $changed->headers->set('X-Razorpay-Signature', $signed->headers->get('X-Razorpay-Signature'));
    $unsigned = Request::create('/api/webhooks/payments', 'POST', content: '{}');

    expect($this->razorpay->hasSigned($signed))->toBeTrue()
        ->and($this->razorpay->hasSigned(razorpayNotification(['event' => 'payment_link.paid'], 'key-secret')))->toBeFalse()
        ->and($this->razorpay->hasSigned($changed))->toBeFalse()
        ->and($this->razorpay->hasSigned($unsigned))->toBeFalse();

    config(['fynnhub.payments.razorpay.webhook_secret' => null]);

    expect($this->razorpay->hasSigned(razorpayNotification(['event' => 'payment_link.paid'], '')))->toBeFalse();
});

it('reads what a notification is about', function () {
    $paid = $this->razorpay->event(razorpayNotification(jsonFixture('razorpay/payment_link_paid')));
    $refund = $this->razorpay->event(razorpayNotification(jsonFixture('razorpay/refund_processed'), eventId: 'evt_2'));
    $other = $this->razorpay->event(razorpayNotification(['event' => 'order.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_1']], 'payment' => ['entity' => ['id' => 'pay_1', 'amount_refunded' => 100]]]]));

    expect($paid)->id->toBe('evt_1')->name->toBe('payment_link.paid')->checkoutId->toBe('plink_1')->refundedPaymentId->toBeNull()
        ->and($refund)->id->toBe('evt_2')->checkoutId->toBeNull()->refundedPaymentId->toBe('pay_1')->refundedMinor->toBe(100000)
        ->and($other)->checkoutId->toBeNull()->refundedPaymentId->toBeNull()->refundedMinor->toBe(0);
});

it('knows a notification without an ID by its content', function () {
    $first = $this->razorpay->event(razorpayNotification(['event' => 'payment_link.paid', 'created_at' => 1], eventId: null));
    $same = $this->razorpay->event(razorpayNotification(['event' => 'payment_link.paid', 'created_at' => 1], eventId: null));
    $another = $this->razorpay->event(razorpayNotification(['event' => 'payment_link.paid', 'created_at' => 2], eventId: null));

    expect($first->id)->toBe($same->id)->not->toBe($another->id);
});

it('needs all three of its keys', function (string $key) {
    expect($this->razorpay->isConfigured())->toBeTrue();

    config(["fynnhub.payments.razorpay.{$key}" => '']);

    expect($this->razorpay->isConfigured())->toBeFalse();
})->with(['key_id', 'key_secret', 'webhook_secret']);
