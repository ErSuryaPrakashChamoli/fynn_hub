<?php

namespace Database\Factories;

use App\Enums\AgreementStatus;
use App\Enums\DeliverableKind;
use App\Enums\ReportingFrequency;
use App\Models\Service;
use App\Models\ServiceAgreement;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceAgreement>
 */
class ServiceAgreementFactory extends Factory
{
    /**
     * An active agreement of the default workspace since the start of the
     * month: 3 posts and 1 report a month.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => fn (): int => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
            'service_id' => Service::factory(),
            'status' => AgreementStatus::Active,
            'starts_on' => today()->startOfMonth(),
            'monthly_fee' => 40000,
            'commitments' => [
                ['kind' => DeliverableKind::SocialPost->value, 'quantity' => 3],
                ['kind' => DeliverableKind::Report->value, 'quantity' => 1],
            ],
            'reporting_frequency' => ReportingFrequency::Monthly,
            'revision_limit' => 2,
        ];
    }
}
