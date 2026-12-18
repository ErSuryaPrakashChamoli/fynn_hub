<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The tables a report can be exported or sent as. The lead list carries
 * customers' details: it is downloaded by hand only, never scheduled. A
 * custom report is the one a schedule or export names.
 */
enum ReportType: string implements HasLabel
{
    case BySource = 'by_source';
    case ByProduct = 'by_product';
    case Deliveries = 'deliveries';
    case LeadQuality = 'lead_quality';
    case Leads = 'leads';
    case Custom = 'custom';

    public function getLabel(): string
    {
        return match ($this) {
            self::BySource => 'Summary by source',
            self::ByProduct => 'Summary by loan product',
            self::Deliveries => 'Delivery performance',
            self::LeadQuality => 'Lead quality',
            self::Leads => 'Lead list',
            self::Custom => 'Custom report',
        };
    }

    public function schedulable(): bool
    {
        return $this !== self::Leads;
    }

    /**
     * @return list<self>
     */
    public static function schedulableCases(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type->schedulable()));
    }
}
