<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ClientDocumentType: string implements HasLabel
{
    case Proposal = 'proposal';
    case Quotation = 'quotation';
    case Contract = 'contract';
    case Agreement = 'agreement';
    case Nda = 'nda';
    case StatementOfWork = 'statement_of_work';
    case Brief = 'brief';
    case BrandGuidelines = 'brand_guidelines';
    case Report = 'report';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Nda => 'NDA',
            self::StatementOfWork => 'Statement of work',
            self::BrandGuidelines => 'Brand guidelines',
            default => $this->name,
        };
    }

    /**
     * Whether documents of this type normally run for a term and renew.
     */
    public function hasTerm(): bool
    {
        return in_array($this, [self::Contract, self::Agreement, self::Nda, self::StatementOfWork], true);
    }
}
