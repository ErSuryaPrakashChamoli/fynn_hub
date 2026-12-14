<?php

namespace App\Filament\Resources\ServiceAgreements\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ServiceAgreements\ServiceAgreementResource;
use App\Models\ClientDocument;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Services\Delivery\DeliveryPlanner;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * @property ServiceAgreement $record
 */
class CreateServiceAgreement extends CreateRecord
{
    protected static string $resource = ServiceAgreementResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        self::assertBelongsToClient($data);

        return [...$data, 'created_by_user_id' => Auth::id()];
    }

    /**
     * An active agreement starts delivering this month straight away.
     */
    protected function afterCreate(): void
    {
        $user = Auth::user();
        $planned = app(DeliveryPlanner::class)->planMonth($this->record, now(), $user instanceof User ? $user : null);

        if ($planned > 0) {
            Notification::make()->title("{$planned} deliverables planned for this month")->success()->send();
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }

    /**
     * The client must be one the member can see, and the contract must be
     * one of that client's documents.
     *
     * @param  array<string, mixed>  $data
     */
    public static function assertBelongsToClient(array $data): void
    {
        if (isset($data['workspace_id']) && ! array_key_exists((int) $data['workspace_id'], ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        if (filled($data['client_document_id'] ?? null)
            && ! ClientDocument::query()->whereKey($data['client_document_id'])->where('workspace_id', $data['workspace_id'] ?? null)->exists()) {
            throw ValidationException::withMessages(['data.client_document_id' => 'Choose a document of this client.']);
        }
    }
}
