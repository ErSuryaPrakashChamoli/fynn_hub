<?php

namespace App\Filament\Resources\CreditNotes\Pages;

use App\Filament\Resources\CreditNotes\CreditNoteResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\CreditNote;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * @property CreditNote $record
 */
class ViewCreditNote extends ViewRecord
{
    protected static string $resource = CreditNoteResource::class;

    public function getTitle(): string
    {
        return 'Credit note '.$this->record->number;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('invoice')
                ->label('Open invoice')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->visible(fn (): bool => $this->record->invoice !== null)
                ->url(fn (): string => InvoiceResource::getUrl('view', ['record' => $this->record->invoice])),
            Action::make('print')
                ->label('Print or save as PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->alpineClickHandler('window.print()'),
        ];
    }
}
