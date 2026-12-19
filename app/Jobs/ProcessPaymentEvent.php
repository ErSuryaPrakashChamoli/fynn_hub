<?php

namespace App\Jobs;

use App\Enums\AlertSeverity;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Models\InboundMessage;
use App\Models\SubscriptionPayment;
use App\Services\Monitoring\AlertManager;
use App\Services\Payments\SubscriptionPayments;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Follows up one recorded notification of the payment provider: asks where
 * the payment page stands, or records a refund. Doing it again changes
 * nothing. Open pages are also asked about every few minutes, so a failure
 * here delays a payment at most.
 */
class ProcessPaymentEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 90;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $inboundMessageId)
    {
        $this->onQueue('sync');
    }

    public function handle(SubscriptionPayments $payments): void
    {
        $message = InboundMessage::query()->withoutGlobalScopes()->find($this->inboundMessageId);

        if ($message === null || $message->status === InboundStatus::Processed) {
            return;
        }

        TenantContext::run(null, function () use ($message, $payments): void {
            $message->forceFill(['status' => InboundStatus::Processing, 'attempts' => $message->attempts + 1])->save();
            $message->forceFill(['status' => InboundStatus::Processed, 'status_reason' => $this->follow($message->decodedBody() ?? [], $payments), 'processed_at' => now()])->save();
        });
    }

    public function failed(?Throwable $exception): void
    {
        InboundMessage::query()->withoutGlobalScopes()->whereKey($this->inboundMessageId)->update([
            'status' => InboundStatus::Failed,
            'status_reason' => Str::limit('Processing failed: '.$exception?->getMessage(), 1000),
            'updated_at' => now(),
        ]);

        TenantContext::run(null, fn () => app(AlertManager::class)->raise('payments.event_processing_failed', AlertSeverity::Warning, 'Payment notifications could not be processed', $exception?->getMessage(), Integration::Payments));
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['inbound:'.$this->inboundMessageId];
    }

    /**
     * @param  array<string, mixed>  $event  as PaymentEvent::summary() wrote it
     */
    private function follow(array $event, SubscriptionPayments $payments): string
    {
        $provider = (string) ($event['provider'] ?? '');

        if (is_string($event['refunded_payment_id'] ?? null)) {
            return $payments->refunded($provider, $event['refunded_payment_id'], (int) ($event['refunded_minor'] ?? 0)) ? 'Refund recorded.' : 'Not a payment of a subscription.';
        }

        $payment = is_string($event['checkout_id'] ?? null)
            ? SubscriptionPayment::query()->where('provider', $provider)->where('provider_checkout_id', $event['checkout_id'])->first()
            : null;

        return $payment === null ? 'Nothing FLI follows.' : "Payment {$payment->reference}: ".mb_strtolower($payments->check($payment)->status->getLabel()).'.';
    }
}
