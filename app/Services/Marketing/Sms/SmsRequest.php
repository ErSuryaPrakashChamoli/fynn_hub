<?php

namespace App\Services\Marketing\Sms;

/**
 * One SMS for the provider: the number in international form, the text,
 * its DLT registration, and whether it needs Unicode (any character
 * outside the GSM alphabet, such as Hindi).
 */
final readonly class SmsRequest
{
    public function __construct(
        public string $to,
        public string $text,
        public DltMessage $dlt,
        public bool $unicode,
        public string $reference,
    ) {}
}
