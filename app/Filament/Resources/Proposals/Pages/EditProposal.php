<?php

namespace App\Filament\Resources\Proposals\Pages;

use App\Filament\Resources\Proposals\ProposalResource;
use App\Filament\Support\DomainRules;
use App\Models\Proposal;
use App\Services\Clients\ProposalManager;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

/**
 * Only drafts are edited; the policy refuses a sent proposal.
 *
 * @property Proposal $record
 */
class EditProposal extends EditRecord
{
    protected static string $resource = ProposalResource::class;

    protected function afterSave(): void
    {
        DomainRules::attempt(fn (): Proposal => app(ProposalManager::class)->recalculate($this->record));
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->label('Delete draft'),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
