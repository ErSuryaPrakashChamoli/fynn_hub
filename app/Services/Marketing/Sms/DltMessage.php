<?php

namespace App\Services\Marketing\Sms;

use App\Enums\SmsCategory;

/**
 * What an Indian SMS provider needs besides the text: the principal
 * entity, the header and the content template the text was checked
 * against.
 */
final readonly class DltMessage
{
    public function __construct(
        public string $entityId,
        public string $header,
        public string $templateId,
        public SmsCategory $category,
    ) {}
}
