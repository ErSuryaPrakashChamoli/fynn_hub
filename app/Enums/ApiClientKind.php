<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a machine client is. The kind decides which endpoints its key opens.
 */
enum ApiClientKind: string implements HasLabel
{
    case Website = 'website';
    case Lms = 'lms';
    case Partner = 'partner';

    public function getLabel(): string
    {
        return match ($this) {
            self::Website => 'Website',
            self::Lms => 'LMS / CRM',
            self::Partner => 'Partner / third-party API',
        };
    }

    /**
     * @return list<ApiAbility>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::Website => [ApiAbility::WebsiteLeads, ApiAbility::LeadsRead],
            self::Lms => [ApiAbility::LmsEvents, ApiAbility::PoolRead, ApiAbility::PoolClaim],
            self::Partner => [ApiAbility::LeadsCreate, ApiAbility::LeadsRead],
        };
    }
}
