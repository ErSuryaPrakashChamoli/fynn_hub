<?php

namespace App\Services\Marketing\WhatsApp;

use App\Models\WhatsAppNumber;

/**
 * What a WhatsApp template message is sent with: the client's number, the
 * approved template's name and language, and the value of each variable
 * in order (with its name when the template names its variables).
 */
final readonly class WhatsAppMessage
{
    /**
     * @param  list<array{name: string|null, text: string}>  $parameters
     */
    public function __construct(
        public WhatsAppNumber $number,
        public string $template,
        public string $language,
        public array $parameters,
    ) {}
}
