<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The external systems an organization connects its own account to.
 */
enum IntegrationType: string implements HasLabel
{
    case Lms = 'lms';
    case Website = 'website';

    public function getLabel(): string
    {
        return match ($this) {
            self::Lms => 'LMS / CRM',
            self::Website => 'Website status push',
        };
    }

    /**
     * @return list<IntegrationProvider>
     */
    public function providers(): array
    {
        return match ($this) {
            self::Lms => [IntegrationProvider::FynnOn, IntegrationProvider::Simulated],
            self::Website => [IntegrationProvider::FynnEdgeWebsite],
        };
    }

    public function feature(): Feature
    {
        return match ($this) {
            self::Lms => Feature::LmsIntegration,
            self::Website => Feature::WebsiteStatusPush,
        };
    }
}
