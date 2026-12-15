<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\DomainRules;
use App\Models\Invoice;
use App\Services\Finance\Invoicing;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

/**
 * Only drafts are edited; the policy refuses an issued invoice.
 *
 * @property Invoice $record
 */
class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function afterSave(): void
    {
        DomainRules::attempt(fn (): Invoice => app(Invoicing::class)->recalculate($this->record));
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
