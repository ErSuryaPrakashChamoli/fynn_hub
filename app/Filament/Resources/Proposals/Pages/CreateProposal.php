<?php

namespace App\Filament\Resources\Proposals\Pages;

use App\Enums\ProposalStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Filament\Support\DomainRules;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Services\Clients\ProposalManager;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * @property Proposal $record
 */
class CreateProposal extends CreateRecord
{
    protected static string $resource = ProposalResource::class;

    /**
     * A proposal is for one open prospect or one of the member's clients.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $prospectId = filled($data['prospect_id'] ?? null) ? (int) $data['prospect_id'] : null;
        $workspaceId = filled($data['workspace_id'] ?? null) ? (int) $data['workspace_id'] : null;

        if (($prospectId === null) === ($workspaceId === null)) {
            throw ValidationException::withMessages(['data.prospect_id' => 'Choose a prospect or a client.']);
        }

        if ($prospectId !== null && ! Prospect::query()->open()->whereKey($prospectId)->exists()) {
            throw ValidationException::withMessages(['data.prospect_id' => 'Choose one of your open prospects.']);
        }

        if ($workspaceId !== null && ! array_key_exists($workspaceId, ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        return [
            ...$data,
            'prospect_id' => $prospectId,
            'workspace_id' => $workspaceId,
            'status' => ProposalStatus::Draft,
            'created_by_user_id' => Auth::id(),
        ];
    }

    protected function afterCreate(): void
    {
        DomainRules::attempt(fn (): Proposal => app(ProposalManager::class)->recalculate($this->record));
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
