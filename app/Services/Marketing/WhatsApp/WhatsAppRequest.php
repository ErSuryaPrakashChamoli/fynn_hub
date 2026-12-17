<?php

namespace App\Services\Marketing\WhatsApp;

/**
 * One WhatsApp template message for the provider: the person's number in
 * international form without the plus (919812345678), the prepared
 * message, and FLI's reference for it.
 */
final readonly class WhatsAppRequest
{
    public function __construct(
        public string $to,
        public WhatsAppMessage $message,
        public string $reference,
    ) {}
}
