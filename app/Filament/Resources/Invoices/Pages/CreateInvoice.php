<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Enums\InvoiceStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\DomainRules;
use App\Models\Invoice;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\Invoicing;
use App\Support\Tenancy\TenantContext;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * @property Invoice $record
 */
class CreateInvoice extends CreateRecord
{
    protected static string $resource = InvoiceResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        return [
            ...$data,
            'status' => InvoiceStatus::Draft,
            'tax_mode' => BillingProfile::for(TenantContext::organization())->taxMode,
            'created_by_user_id' => Auth::id(),
        ];
    }

    protected function afterCreate(): void
    {
        DomainRules::attempt(fn (): Invoice => app(Invoicing::class)->recalculate($this->record));
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
