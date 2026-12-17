<?php

namespace App\Services\Marketing\Drivers;

use App\Enums\MessageChannel;

/**
 * The driver for each channel. SMS works once a DLT provider adapter is
 * configured (O-10); WhatsApp has none until its account is connected
 * (O-09). Campaigns on a channel without a driver cannot be scheduled.
 */
class DriverRegistry
{
    public function __construct(private EmailDriver $email, private SmsDriver $sms) {}

    public function for(MessageChannel $channel): ?MessageDriver
    {
        $driver = match ($channel) {
            MessageChannel::Email => $this->email,
            MessageChannel::Sms => $this->sms,
            default => null,
        };

        return $driver?->isAvailable() === true ? $driver : null;
    }

    /**
     * @return list<MessageChannel>
     */
    public function availableChannels(): array
    {
        return array_values(array_filter(MessageChannel::cases(), fn (MessageChannel $channel): bool => $this->for($channel) !== null));
    }
}
