<?php

namespace App\Services\Consent;

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use Carbon\CarbonImmutable;

/**
 * A consent statement that arrived with a lead, before it is written to
 * the person's ledger.
 */
final readonly class ConsentStatement
{
    /**
     * @param  array<string, mixed>  $evidence  non-sensitive context, such as a checkbox key or import ID
     */
    public function __construct(
        public ConsentPurpose $purpose,
        public ConsentStatus $status,
        public ConsentSource $source,
        public ConsentChannel $channel = ConsentChannel::Any,
        public ?string $wording = null,
        public ?CarbonImmutable $capturedAt = null,
        public array $evidence = [],
    ) {}
}
