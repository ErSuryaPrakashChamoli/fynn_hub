<?php

namespace App\Filament\Resources\Invoices;

use App\Enums\Feature;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\TaxMode;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Invoices\RelationManagers\CreditNotesRelationManager;
use App\Filament\Resources\Invoices\RelationManagers\PaymentsRelationManager;
use App\Models\Invoice;
use App\Models\Workspace;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\Invoicing;
use App\Services\Platform\Entitlements;
use App\Support\Finance\GstStates;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Invoices to clients: drafts by hand or from retainers, issued with a
 * number and the parties' details, paid in full or in part, reduced by
 * credit notes, sent by email and shown to the client in the portal.
 */
class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCurrencyRupee;

    protected static ?int $navigationSort = 1;

    public const Currencies = ['INR' => 'INR', 'USD' => 'USD', 'EUR' => 'EUR', 'GBP' => 'GBP', 'AED' => 'AED', 'SGD' => 'SGD', 'AUD' => 'AUD', 'CAD' => 'CAD'];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Finance) && parent::canAccess();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return Gate::allows(Permission::ViewFinance->value) ? 'Finance' : null;
    }

    /**
     * Client users never see drafts.
     *
     * @return Builder<Invoice>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->when(! Gate::allows(Permission::ViewFinance->value), fn (Builder $query) => $query->where('status', '!=', InvoiceStatus::Draft));
    }

    public static function form(Schema $schema): Schema
    {
        $profile = fn (): BillingProfile => BillingProfile::for(TenantContext::organization());

        return $schema
            ->components([
                Section::make('Invoice')
                    ->schema([
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (mixed $state, Set $set) => $set('place_of_supply', app(Invoicing::class)->defaultPlaceOfSupply(Workspace::query()->find($state))))
                            ->disabledOn('edit'),
                        Select::make('currency')
                            ->options(self::Currencies)
                            ->default(fn (): string => $profile()->currency)
                            ->required()
                            ->selectablePlaceholder(false),
                        Select::make('place_of_supply')
                            ->label('Place of supply')
                            ->options(GstStates::options())
                            ->searchable()
                            ->required(fn (): bool => $profile()->taxMode === TaxMode::Gst)
                            ->visible(fn (): bool => $profile()->taxMode === TaxMode::Gst)
                            ->helperText('Within your state, tax is split into CGST and SGST; otherwise IGST.'),
                        Textarea::make('notes')->rows(2)->maxLength(2000)->columnSpanFull(),
                    ])
                    ->columns(3),
                Section::make('Lines')
                    ->schema([
                        Repeater::make('lines')
                            ->relationship()
                            ->hiddenLabel()
                            ->orderColumn('position')
                            ->table([
                                TableColumn::make('Description'),
                                TableColumn::make('SAC/HSN')->width('8rem'),
                                TableColumn::make('Quantity')->width('7rem'),
                                TableColumn::make('Unit price')->width('10rem'),
                                TableColumn::make('Tax %')->width('6rem'),
                            ])
                            ->schema([
                                TextInput::make('description')->required()->maxLength(500),
                                TextInput::make('sac_code')->maxLength(10)->default(fn (): ?string => $profile()->defaultSacCode),
                                TextInput::make('quantity')->numeric()->required()->default(1)->minValue(0.01)->maxValue(99_999.99)->step(0.01),
                                TextInput::make('unit_price')->numeric()->required()->minValue(0)->maxValue(9_999_999_999.99)->step(0.01),
                                TextInput::make('tax_rate')
                                    ->numeric()
                                    ->required()
                                    ->default(fn (): float => $profile()->defaultTaxRate)
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->step(0.01)
                                    ->disabled(fn (): bool => $profile()->taxMode === TaxMode::None)
                                    ->dehydrated(),
                            ])
                            ->minItems(1)
                            ->maxItems(100)
                            ->defaultItems(1)
                            ->addActionLabel('Add line'),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                ViewEntry::make('document')
                    ->hiddenLabel()
                    ->view('filament.infolists.invoice-document')
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')->placeholder('Draft')->searchable()->sortable(),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->searchable()
                    ->visible(fn (): bool => count(ClientRequestResource::workspaceOptions()) > 1),
                TextColumn::make('issue_date')->label('Issued')->date('d M Y')->placeholder('—')->sortable(),
                TextColumn::make('due_date')
                    ->label('Due')
                    ->date('d M Y')
                    ->placeholder('—')
                    ->sortable()
                    ->color(fn (Invoice $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('total')->money(fn (Invoice $record): string => $record->currency, locale: 'en_IN')->sortable(),
                TextColumn::make('balance')
                    ->state(fn (Invoice $record): ?float => in_array($record->status, [InvoiceStatus::Issued, InvoiceStatus::Paid], true) ? $record->balance() : null)
                    ->money(fn (Invoice $record): string => $record->currency, locale: 'en_IN')
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (Invoice $record): string => $record->isOverdue() ? 'Overdue' : $record->status->getLabel())
                    ->color(fn (Invoice $record): string => $record->isOverdue() ? 'danger' : $record->status->getColor()),
            ])
            ->filters([
                SelectFilter::make('status')->options(InvoiceStatus::class),
                Filter::make('overdue')->label('Overdue')->toggle()->query(fn (Builder $query) => $query->overdue()),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            'payments' => PaymentsRelationManager::class,
            'creditNotes' => CreditNotesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
            'create' => CreateInvoice::route('/create'),
            'view' => ViewInvoice::route('/{record}'),
            'edit' => EditInvoice::route('/{record}/edit'),
        ];
    }
}
