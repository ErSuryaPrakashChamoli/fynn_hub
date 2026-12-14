<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a prospective client is in the agency's sales pipeline. Won and
 * lost are reached only through ProspectPipeline::win() and lose().
 */
enum ProspectStage: string implements HasColor, HasLabel
{
    case New = 'new';
    case Contacted = 'contacted';
    case Qualified = 'qualified';
    case ProposalSent = 'proposal_sent';
    case Negotiation = 'negotiation';
    case Won = 'won';
    case Lost = 'lost';

    public function getLabel(): string
    {
        return match ($this) {
            self::ProposalSent => 'Proposal sent',
            default => $this->name,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New => 'gray',
            self::Contacted, self::Qualified => 'info',
            self::ProposalSent, self::Negotiation => 'warning',
            self::Won => 'success',
            self::Lost => 'danger',
        };
    }

    /**
     * Likelihood of winning, in percent, used for the weighted pipeline value.
     */
    public function probability(): int
    {
        return match ($this) {
            self::New => 10,
            self::Contacted => 20,
            self::Qualified => 40,
            self::ProposalSent => 60,
            self::Negotiation => 80,
            self::Won => 100,
            self::Lost => 0,
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Won, self::Lost], true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return array_values(array_filter(self::cases(), fn (self $stage): bool => $stage->isOpen()));
    }
}
