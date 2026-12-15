<?php

namespace App\Services\Marketing\Drivers;

use App\Enums\MessageChannel;
use App\Models\MarketingMessage;
use App\Services\Marketing\RenderedMessage;

/**
 * Sends a message through one channel's provider.
 */
interface MessageDriver
{
    public function channel(): MessageChannel;

    /**
     * Whether the current organization can send on this channel.
     */
    public function isAvailable(): bool;

    public function send(MarketingMessage $message, string $address, RenderedMessage $content): DriverResult;
}
