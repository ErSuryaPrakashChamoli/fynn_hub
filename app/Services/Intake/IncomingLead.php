<?php

namespace App\Services\Intake;

use App\Enums\LeadChannel;
use App\Models\LeadSource;
use App\Services\Consent\ConsentStatement;
use Carbon\CarbonImmutable;

/**
 * A lead translated from a source's format into FynnHub's canonical shape.
 * Every source adapter produces one; LeadIntake consumes it.
 */
final readonly class IncomingLead
{
    /**
     * @param  array<string, mixed>  $attribution  keys of LeadAttribution
     * @param  array<string, mixed>  $extra  source-specific, non-sensitive details
     * @param  array<string, mixed>  $snapshot  the full canonical record kept (encrypted) on the submission
     * @param  list<ConsentStatement>  $consents  consent given or refused with this submission
     */
    public function __construct(
        public LeadSource $source,
        public ?string $name = null,
        public ?string $mobile = null,
        public ?string $rawMobile = null,
        public ?string $email = null,
        public ?string $product = null,
        public ?string $productName = null,
        public ?float $amount = null,
        public ?string $city = null,
        public ?string $state = null,
        public ?string $pincode = null,
        public ?string $employmentType = null,
        public ?float $monthlyIncome = null,
        public ?string $companyName = null,
        public ?string $businessName = null,
        public ?string $externalId = null,
        public string $event = 'lead.created',
        public ?string $formType = null,
        public ?string $formName = null,
        public ?CarbonImmutable $submittedAt = null,
        public ?string $message = null,
        public ?LeadChannel $channel = null,
        public ?string $websiteLeadId = null,
        public ?string $metaLeadId = null,
        public array $attribution = [],
        public array $extra = [],
        public array $snapshot = [],
        public ?int $workspaceId = null,
        public array $consents = [],
    ) {}

    public function isRepeatEvent(): bool
    {
        return $this->event !== 'lead.created';
    }
}
