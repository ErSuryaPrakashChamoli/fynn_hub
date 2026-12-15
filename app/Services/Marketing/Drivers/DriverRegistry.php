<?php

namespace App\Services\Marketing\Drivers;

use App\Enums\MessageChannel;

/**
 * The driver for each channel. SMS and WhatsApp have none until a provider
 * account is connected (C1), so campaigns on them cannot be scheduled.
 */
class DriverRegistry
{
    public function __construct(private EmailDriver $email) {}

    public function for(MessageChannel $channel): ?MessageDriver
    {
        $driver = match ($channel) {
            MessageChannel::Email => $this->email,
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
