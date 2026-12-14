<?php

namespace App\Console\Commands;

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Models\OutboundDelivery;
use App\Services\Outbound\OutboundDispatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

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

        foreach (DeliveryTarget::cases() as $target) {
            if (! $dispatcher->isEnabled($target)) {
                continue;
            }

            OutboundDelivery::query()
                ->due()
                ->where('target', $target)
                ->orderBy('id')
                ->limit((int) config('fynnhub.retries.relay_batch_size'))
                ->get()
                ->each(function (OutboundDelivery $delivery) use ($dispatcher, &$queued): void {
                    $queued += (int) $dispatcher->dispatch($delivery);
                });
        }

        $this->components->info("Queued {$queued} delivery(ies); recovered {$recovered} stuck.");

        return self::SUCCESS;
    }
}
