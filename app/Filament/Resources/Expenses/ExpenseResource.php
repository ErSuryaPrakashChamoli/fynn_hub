<?php

namespace App\Filament\Resources\Expenses;

use App\Enums\AgreementStatus;
use App\Enums\AssetScanStatus;
use App\Enums\ExpenseCategory;
use App\Enums\Feature;
use App\Enums\TaxMode;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Expenses\Pages\CreateExpense;
use App\Filament\Resources\Expenses\Pages\EditExpense;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\TimeEntries\TimeEntryResource;
use App\Filament\Support\DomainRules;
use App\Models\Expense;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Services\Finance\BillingProfile;
use App\Services\Finance\ExpenseLedger;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * What the organization spends, for clients or on itself, with receipts.
 * Billable expenses are charged on to the client from a draft invoice.
 */
class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 2;

    public const array ReceiptTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Finance) && parent::canAccess();
    }

    /**
     * Members limited to some clients see those clients' expenses only.
     *
     * @return Builder<Expense>
     */
    public static function getEloquentQuery(): Builder
    {
        $visible = TenantContext::workspaceIds();

        return parent::getEloquentQuery()->when($visible !== null, fn (Builder $query) => $query->whereIn('workspace_id', $visible));
    }

    public static function form(Schema $schema): Schema
    {
        $profile = fn (): BillingProfile => BillingProfile::for(TenantContext::organization());

        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->placeholder('None: the organization\'s own expense')
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(function (Set $set): void {
                                $set('service_agreement_id', null);
                                $set('project_id', null);
                            }),
                        Select::make('service_agreement_id')
                            ->label('For the service')
                            ->options(fn (Get $get): array => filled($get('workspace_id'))
                                ? ServiceAgreement::query()->where('workspace_id', $get('workspace_id'))->where('status', '!=', AgreementStatus::Draft)->with('service')->latest('id')->get()
                                    ->mapWithKeys(fn (ServiceAgreement $agreement): array => [$agreement->getKey() => $agreement->name])->all()
                                : [])
                            ->visible(fn (Get $get): bool => filled($get('workspace_id'))),
                        Select::make('project_id')
                            ->label('For the project')
                            ->options(fn (Get $get): array => filled($get('workspace_id')) ? TimeEntryResource::projectOptions((int) $get('workspace_id')) : [])
                            ->visible(fn (Get $get): bool => filled($get('workspace_id'))),
                        Select::make('category')->options(ExpenseCategory::class)->required(),
                        TextInput::make('description')->required()->maxLength(255),
                        TextInput::make('vendor')->label('Paid to')->maxLength(200),
                        DatePicker::make('spent_on')
                            ->label('Date')
                            ->required()
                            ->maxDate(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString())
                            ->default(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString()),
                        Select::make('currency')
                            ->options(InvoiceResource::Currencies)
                            ->default(fn (): string => $profile()->currency)
                            ->required()
                            ->selectablePlaceholder(false),
                        TextInput::make('amount')
                            ->label('Amount paid')
                            ->helperText('Including any tax.')
                            ->numeric()
                            ->required()
                            ->minValue(0.01)
                            ->maxValue(9_999_999_999.99)
                            ->step(0.01),
                        TextInput::make('tax_amount')
                            ->label('Tax you can claim back')
                            ->helperText('Input tax credit, if any. A billable expense is charged on at the amount paid less this.')
                            ->numeric()
                            ->default(0)
                            ->minValue(0)
                            ->lte('amount')
                            ->step(0.01)
                            ->visible(fn (): bool => $profile()->taxMode !== TaxMode::None),
                        Toggle::make('billable')
                            ->label('Charge on to the client')
                            ->helperText('Add it to one of the client\'s draft invoices from the invoice.')
                            ->visible(fn (Get $get): bool => filled($get('workspace_id')))
                            ->inline(false),
                        FileUpload::make('receipt_path')
                            ->label('Receipt')
                            ->disk(fn (): string => (string) config('fynnhub.finance.receipts_disk'))
                            ->directory(fn (): string => config('fynnhub.finance.receipts_directory').'/'.TenantContext::id())
                            ->visibility('private')
                            ->acceptedFileTypes(self::ReceiptTypes)
                            ->maxSize(fn (): int => (int) config('fynnhub.finance.max_receipt_kilobytes'))
                            ->storeFileNamesIn('receipt_name')
                            ->preventFilePathTampering()
                            ->downloadable(false)
                            ->openable(false)
                            ->columnSpanFull(),
                        Textarea::make('notes')->rows(2)->maxLength(1000)->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace'))
            ->defaultSort('spent_on', 'desc')
            ->columns([
                TextColumn::make('spent_on')->label('Date')->date('d M Y')->sortable(),
                TextColumn::make('description')->searchable()->limit(50)->description(fn (Expense $record): ?string => $record->vendor),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client')
                    ->placeholder('Own expense'),
                TextColumn::make('category')->badge()->color('gray'),
                TextColumn::make('amount')->money(fn (Expense $record): string => $record->currency, locale: 'en_IN')->sortable(),
                TextColumn::make('billing')
                    ->label('Charged on')
                    ->badge()
                    ->state(fn (Expense $record): ?string => match (true) {
                        ! $record->billable => null,
                        $record->isBilled() => 'On an invoice',
                        default => 'To bill',
                    })
                    ->color(fn (?string $state): string => $state === 'To bill' ? 'warning' : 'success')
                    ->placeholder('—'),
                TextColumn::make('receipt_scan_status')
                    ->label('Receipt scan')
                    ->badge()
                    ->tooltip(fn (Expense $record): ?string => $record->receipt_scan_detail)
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('category')->options(ExpenseCategory::class),
                Filter::make('to_bill')->label('To bill')->toggle()->query(fn (Builder $query) => $query->unbilled()),
                TernaryFilter::make('has_receipt')
                    ->label('Receipt')
                    ->trueLabel('With a receipt')
                    ->falseLabel('Without a receipt')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('receipt_path'),
                        false: fn (Builder $query) => $query->whereNull('receipt_path'),
                    ),
            ])
            ->recordActions([
                Action::make('receipt')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->authorize('view')
                    ->visible(fn (Expense $record): bool => filled($record->receipt_path) && $record->scanStatus() !== AssetScanStatus::Infected)
                    ->action(function (Expense $record): StreamedResponse {
                        $user = Auth::user();
                        abort_unless($user instanceof User, 403);

                        return DomainRules::attempt(fn (): StreamedResponse => app(ExpenseLedger::class)->downloadReceipt($record, $user), 'Not available');
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * Only the member's clients; an expense with no client is never
     * billable; with no tax to claim back outside tax registration.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalise(array $data): array
    {
        $workspaceId = filled($data['workspace_id'] ?? null) ? (int) $data['workspace_id'] : null;

        if ($workspaceId !== null && ! array_key_exists($workspaceId, ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        return [
            ...$data,
            'workspace_id' => $workspaceId,
            'billable' => $workspaceId !== null && (bool) ($data['billable'] ?? false),
            'tax_amount' => BillingProfile::for(TenantContext::organization())->taxMode === TaxMode::None ? 0 : ($data['tax_amount'] ?? 0),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExpenses::route('/'),
            'create' => CreateExpense::route('/create'),
            'edit' => EditExpense::route('/{record}/edit'),
        ];
    }
}
