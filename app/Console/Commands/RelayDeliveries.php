<?php

namespace App\Console\Commands;

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Models\IntegrationConnection;
use App\Models\OutboundDelivery;
use App\Services\Outbound\OutboundDispatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('fynnhub:deliveries-relay')]
#[Description('Queue outbox deliveries that are due, and recover deliveries stuck in "sending"')]
class RelayDeliveries extends Command
{
    public function handle(OutboundDispatcher $dispatcher): int
    {
        $recovered = OutboundDelivery::query()
            ->where('status', DeliveryStatus::Sending)
            ->where('last_attempted_at', '<', now()->subMinutes(10))
            ->update(['status' => DeliveryStatus::Retrying, 'next_attempt_at' => now(), 'last_error' => 'Recovered after the worker stopped mid-delivery.']);

        $queued = 0;

        // Group due work by organization, target and connection, so leads
        // whose LMS or website is not connected never crowd out the others.
        $pairs = OutboundDelivery::query()->due()->select(['organization_id', 'target'])->distinct()->get();

        foreach ($pairs as $pair) {
            TenantContext::run($pair->organization_id, function () use ($pair, $dispatcher, &$queued): void {
                foreach ($this->groups($pair->target, $dispatcher) as $deliveries) {
                    $deliveries
                        ->orderBy('id')
                        ->limit((int) config('fynnhub.retries.relay_batch_size'))
                        ->get()
                        ->each(function (OutboundDelivery $delivery) use ($dispatcher, &$queued): void {
                            $queued += (int) $dispatcher->dispatch($delivery);
                        });
                }
            });
        }

        $this->components->info("Queued {$queued} delivery(ies); recovered {$recovered} stuck.");

        return self::SUCCESS;
    }

    /**
     * The current organization's due deliveries for a target, one query for
     * each usable LMS or website connection, or one for a conversion
     * platform that is reported to.
     *
     * @return list<Builder<OutboundDelivery>>
     */
    private function groups(DeliveryTarget $target, OutboundDispatcher $dispatcher): array
    {
        $due = OutboundDelivery::query()->due()->where('target', $target);
        $type = $target->integrationType();

        if ($type === null) {
            return $dispatcher->isEnabled($target) ? [$due] : [];
        }

        return IntegrationConnection::query()
            ->where('type', $type)
            ->orderBy('id')
            ->get()
            ->filter(fn (IntegrationConnection $connection): bool => $connection->isUsable())
            ->map(fn (IntegrationConnection $connection): Builder => $due->clone()->whereIn('lead_id', $connection->leads()->select('leads.id')))
            ->values()
            ->all();
    }
}
