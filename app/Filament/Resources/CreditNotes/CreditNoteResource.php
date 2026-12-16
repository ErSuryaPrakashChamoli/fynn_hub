<?php

namespace App\Filament\Resources\CreditNotes;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\CreditNotes\Pages\ListCreditNotes;
use App\Filament\Resources\CreditNotes\Pages\ViewCreditNote;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\CreditNote;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Credit notes issued against invoices, to read and print. They are issued
 * from the invoice they reduce.
 */
class CreditNoteResource extends Resource
{
    protected static ?string $model = CreditNote::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'number';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Finance) && parent::canAccess();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return Gate::allows(Permission::ViewFinance->value) ? 'Finance' : null;
    }

    /**
     * @return Builder<CreditNote>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['invoice', 'workspace']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                ViewEntry::make('document')
                    ->hiddenLabel()
                    ->view('filament.infolists.credit-note-document')
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->sortable(),
                TextColumn::make('invoice.number')
                    ->label('Invoice')
                    ->url(fn (CreditNote $record): ?string => $record->invoice === null ? null : InvoiceResource::getUrl('view', ['record' => $record->invoice])),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->visible(fn (): bool => count(ClientRequestResource::workspaceOptions()) > 1),
                TextColumn::make('issue_date')->label('Issued')->date('d M Y')->sortable(),
                TextColumn::make('total')->money(fn (CreditNote $record): string => $record->currency, locale: 'en_IN')->sortable(),
                TextColumn::make('reason')->limit(60)->wrap(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateHeading('No credit notes')
            ->emptyStateDescription('Issue a credit note from the invoice it reduces.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCreditNotes::route('/'),
            'view' => ViewCreditNote::route('/{record}'),
        ];
    }
}
