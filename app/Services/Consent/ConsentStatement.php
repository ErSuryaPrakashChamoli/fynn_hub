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
     * @param  int|null  $recordedByUserId  the team member who took the statement down, for a lead entered by hand
     */
    public function __construct(
        public ConsentPurpose $purpose,
        public ConsentStatus $status,
        public ConsentSource $source,
        public ConsentChannel $channel = ConsentChannel::Any,
        public ?string $wording = null,
        public ?CarbonImmutable $capturedAt = null,
        public array $evidence = [],
        public ?int $recordedByUserId = null,
    ) {}

    /**
     * The yes or no of an answer that passed Laravel's `boolean` rule
     * (true, false, 1, 0, "1" or "0"); null when there is no answer.
     */
    public static function yesOrNo(mixed $answer): ?bool
    {
        return match (true) {
            $answer === true, $answer === 1, $answer === '1' => true,
            $answer === false, $answer === 0, $answer === '0' => false,
            default => null,
        };
    }
}
