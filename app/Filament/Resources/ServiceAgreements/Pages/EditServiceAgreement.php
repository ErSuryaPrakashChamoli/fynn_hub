<?php

namespace App\Filament\Resources\ServiceAgreements\Pages;

use App\Filament\Resources\ServiceAgreements\ServiceAgreementResource;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Services\Delivery\DeliveryPlanner;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

/**
 * @property ServiceAgreement $record
 */
class EditServiceAgreement extends EditRecord
{
    protected static string $resource = ServiceAgreementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        CreateServiceAgreement::assertBelongsToClient([...$data, 'workspace_id' => $this->record->workspace_id]);

        return $data;
    }

    /**
     * Raised commitments are topped up for the current month at once.
     */
    protected function afterSave(): void
    {
        $user = Auth::user();
        app(DeliveryPlanner::class)->planMonth($this->record, now(), $user instanceof User ? $user : null);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
