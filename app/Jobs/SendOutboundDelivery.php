<?php

namespace App\Jobs;

use App\Models\OutboundDelivery;
use App\Services\Outbound\DeliveryProcessor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one outbox row (to the LMS or the website). Retries are scheduled by
 * the outbox itself, so the job runs once; a crash puts the delivery back in
 * "retrying" and leaves the failed job visible in Horizon.
 */
class SendOutboundDelivery implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(public int $deliveryId) {}

    public function uniqueId(): string
    {
        return (string) $this->deliveryId;
    }

    public function handle(DeliveryProcessor $processor): void
    {
        TenantContext::run($this->organizationId(), fn () => $processor->process($this->deliveryId));
    }

    public function failed(?Throwable $exception): void
    {
        TenantContext::run($this->organizationId(), fn () => app(DeliveryProcessor::class)->recordCrash($this->deliveryId, $exception));
    }

    /**
     * Deliveries always run inside the organization that owns them, so the
     * organization's own LMS or website connection is used.
     */
    private function organizationId(): ?int
    {
        return OutboundDelivery::query()->withoutGlobalScopes()->whereKey($this->deliveryId)->value('organization_id');
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['delivery:'.$this->deliveryId];
    }
}
