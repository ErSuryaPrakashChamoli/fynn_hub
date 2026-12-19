<?php

namespace App\Services\Payments;

use App\Enums\Integration;
use App\Services\Monitoring\HttpCallLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Razorpay Payment Links: one hosted page per payment, paid in full by
 * card, UPI, net banking or wallet. FLI signs in with HTTP Basic
 * authentication (key ID and key secret); keys starting "rzp_test_" take
 * no real money. Webhooks are signed with the webhook's own secret over
 * the raw body, may arrive more than once and in any order, and carry
 * their ID in x-razorpay-event-id.
 */
class RazorpayPaymentLinks implements PaymentProvider
{
    public function __construct(private HttpCallLogger $logger) {}

    public function name(): string
    {
        return 'razorpay';
    }

    public function isConfigured(): bool
    {
        return filled(config('fynnhub.payments.razorpay.key_id')) && filled(config('fynnhub.payments.razorpay.key_secret')) && filled(config('fynnhub.payments.razorpay.webhook_secret'));
    }

    public function open(PaymentRequest $request): PaymentPage
    {
        $link = $this->call('payment_link_create', 'POST', '/payment_links', [
            'amount' => $request->amountMinor,
            'currency' => $request->currency,
            'accept_partial' => false,
            'reference_id' => $request->reference,
            'description' => Str::limit($request->description, 2000),
            'expire_by' => $request->expiresAt->getTimestamp(),
            // Nobody's contact details are sent, so there is nobody to tell.
            'notify' => ['sms' => false, 'email' => false],
            'reminder_enable' => false,
            'callback_url' => $request->returnUrl,
            'callback_method' => 'get',
        ]);

        $id = $link['id'] ?? null;
        $url = $link['short_url'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new PaymentProviderException('Razorpay did not return a payment page.');
        }

        return new PaymentPage($id, $url);
    }

    public function state(string $checkoutId): PaymentState
    {
        $link = $this->call('payment_link_fetch', 'GET', '/payment_links/'.rawurlencode($checkoutId));

        return match ($link['status'] ?? null) {
            'paid' => $this->paid($link),
            'created', 'partially_paid' => PaymentState::open(),
            'expired', 'cancelled' => PaymentState::closed(),
            default => throw new PaymentProviderException('Razorpay did not say where the payment stands.'),
        };
    }

    public function cancel(string $checkoutId): void
    {
        $this->call('payment_link_cancel', 'POST', '/payment_links/'.rawurlencode($checkoutId).'/cancel');
    }

    public function hasSigned(Request $request): bool
    {
        $secret = (string) config('fynnhub.payments.razorpay.webhook_secret');
        $signature = (string) $request->header('X-Razorpay-Signature', '');

        return $secret !== '' && $signature !== '' && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    public function event(Request $request): PaymentEvent
    {
        $body = $request->json()->all();
        $name = is_string($body['event'] ?? null) ? Str::limit($body['event'], 100, '') : 'unknown';
        $text = fn (string $path): ?string => is_string(data_get($body, $path)) && data_get($body, $path) !== '' ? data_get($body, $path) : null;

        return new PaymentEvent(
            // Razorpay repeats the ID when it sends the same event again.
            id: Str::limit((string) ($request->header('x-razorpay-event-id') ?: hash('sha256', $request->getContent())), 150, ''),
            name: $name,
            checkoutId: str_starts_with($name, 'payment_link.') ? $text('payload.payment_link.entity.id') : null,
            refundedPaymentId: $name === 'refund.processed' ? $text('payload.payment.entity.id') : null,
            refundedMinor: $name === 'refund.processed' ? max(0, (int) data_get($body, 'payload.payment.entity.amount_refunded')) : 0,
        );
    }

    /**
     * @param  array<string, mixed>  $link
     */
    private function paid(array $link): PaymentState
    {
        $payment = collect((array) ($link['payments'] ?? []))->first(fn (mixed $payment): bool => is_array($payment) && is_string($payment['payment_id'] ?? null) && ($payment['status'] ?? null) === 'captured');

        if ($payment === null || ! is_numeric($link['amount_paid'] ?? null) || ! is_string($link['currency'] ?? null)) {
            throw new PaymentProviderException('Razorpay says the page is paid, but not with which payment.');
        }

        return PaymentState::paid(
            $payment['payment_id'],
            (int) $link['amount_paid'],
            strtoupper($link['currency']),
            is_string($payment['method'] ?? null) ? $payment['method'] : null,
            is_numeric($payment['created_at'] ?? null) ? CarbonImmutable::createFromTimestampUTC((int) $payment['created_at']) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws PaymentProviderException
     */
    private function call(string $operation, string $method, string $path, array $body = []): array
    {
        $url = rtrim((string) config('fynnhub.payments.razorpay.url'), '/').$path;
        $started = hrtime(true);

        try {
            $request = Http::withBasicAuth((string) config('fynnhub.payments.razorpay.key_id'), (string) config('fynnhub.payments.razorpay.key_secret'))
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('fynnhub.payments.razorpay.timeout_seconds'))
                ->connectTimeout(10)
                ->withUserAgent('FynnHub/1.0');
            $response = $method === 'GET' ? $request->get($url) : $request->post($url, $body);
        } catch (ConnectionException $exception) {
            $error = 'Razorpay could not be reached ('.Str::limit($exception->getMessage(), 200).').';
            $this->logger->record(Integration::Payments, $operation, $method, $url, null, $this->elapsed($started), false, $error);

            throw new PaymentProviderException($error);
        }

        $json = $response->json();
        $problem = $response->successful() && is_array($json) ? null : $this->problem($response);
        $this->logger->record(Integration::Payments, $operation, $method, $url, $response->status(), $this->elapsed($started), $problem === null, $problem);

        if ($problem !== null) {
            throw new PaymentProviderException($problem);
        }

        return $json;
    }

    private function problem(Response $response): string
    {
        $description = $response->json('error.description');
        $status = $response->status().': '.Str::limit(is_string($description) ? $description : 'no message', 200);

        return match (true) {
            $response->status() === 401 => "Razorpay refused FLI's sign-in ({$status}). Check FLI_RAZORPAY_KEY_ID and FLI_RAZORPAY_KEY_SECRET.",
            $response->status() === 429 || $response->serverError() => "Razorpay could not answer now ({$status}).",
            default => "Razorpay refused the request ({$status}).",
        };
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
