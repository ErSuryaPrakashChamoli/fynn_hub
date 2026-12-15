<?php

namespace App\Filament\Resources\Invoices\RelationManagers;

use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Finance\Invoicing;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Payments recorded against an issued invoice, for finance staff. A
 * payment recorded by mistake can be removed; the invoice is open again.
 */
class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Payments';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Invoice
            && $ownerRecord->status !== InvoiceStatus::Draft
            && Gate::allows(Permission::ViewFinance->value);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        /** @var Invoice $invoice */
        $invoice = $this->getOwnerRecord();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('recordedBy'))
            ->defaultSort('received_on', 'desc')
            ->columns([
                TextColumn::make('received_on')->label('Received')->date('d M Y'),
                TextColumn::make('amount')->money($invoice->currency, locale: 'en_IN'),
                TextColumn::make('method')->badge()->color('gray'),
                TextColumn::make('reference')->placeholder('—'),
                TextColumn::make('recordedBy.name')->label('Recorded by')->placeholder('—'),
                TextColumn::make('notes')->placeholder('—')->wrap()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('remove')
                    ->label('Remove')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Removes a payment recorded by mistake. The invoice is open again for the amount.')
                    ->visible(fn (): bool => Gate::allows('manage', $invoice) && $invoice->status !== InvoiceStatus::Void)
                    ->action(function (InvoicePayment $record) use ($invoice): void {
                        abort_unless(Gate::allows('manage', $invoice), 403);
                        app(Invoicing::class)->removePayment($record);
                        $this->redirect(InvoiceResource::getUrl('view', ['record' => $invoice]));
                    }),
            ])
            ->emptyStateHeading('No payments recorded');
    }
}
