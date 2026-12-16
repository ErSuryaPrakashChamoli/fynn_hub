<?php

namespace App\Filament\Resources\Invoices\RelationManagers;

use App\Enums\InvoiceStatus;
use App\Filament\Resources\CreditNotes\CreditNoteResource;
use App\Models\CreditNote;
use App\Models\Invoice;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * The credit notes issued against an invoice, for finance staff and the
 * client's users alike.
 */
class CreditNotesRelationManager extends RelationManager
{
    protected static string $relationship = 'creditNotes';

    protected static ?string $title = 'Credit notes';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Invoice
            && $ownerRecord->status !== InvoiceStatus::Draft
            && Gate::allows('viewAny', CreditNote::class);
    }

    public function table(Table $table): Table
    {
        /** @var Invoice $invoice */
        $invoice = $this->getOwnerRecord();

        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('number'),
                TextColumn::make('issue_date')->label('Issued')->date('d M Y'),
                TextColumn::make('total')->money($invoice->currency, locale: 'en_IN'),
                TextColumn::make('reason')->wrap(),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Open')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (CreditNote $record): string => CreditNoteResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading('No credit notes');
    }
}
