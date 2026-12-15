<?php

namespace App\Filament\Resources\Proposals;

use App\Enums\ChargeFrequency;
use App\Enums\Feature;
use App\Enums\ProposalStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Proposals\Pages\CreateProposal;
use App\Filament\Resources\Proposals\Pages\EditProposal;
use App\Filament\Resources\Proposals\Pages\ListProposals;
use App\Filament\Resources\Proposals\Pages\ViewProposal;
use App\Models\Proposal;
use App\Models\Prospect;
use App\Models\Service;
use App\Services\Finance\BillingProfile;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Priced proposals to prospects and clients: monthly services from the
 * catalogue and one-time work, sent with a private link the client
 * answers through, and set up as agreements and an invoice once accepted.
 */
class ProposalResource extends Resource
{
    protected static ?string $model = Proposal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Clients';

    protected static ?int $navigationSort = 0;

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::AgencyCrm) && parent::canAccess();
    }

    /**
     * Members limited to some clients see proposals to prospects and to
     * those clients only.
     *
     * @return Builder<Proposal>
     */
    public static function getEloquentQuery(): Builder
    {
        $visible = TenantContext::workspaceIds();

        return parent::getEloquentQuery()
            ->when($visible !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('workspace_id')->orWhereIn('workspace_id', $visible)));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Proposal')
                    ->schema([
                        Select::make('prospect_id')
                            ->label('Prospect')
                            ->options(fn (Get $get): array => Prospect::query()
                                ->where(fn (Builder $query) => $query->open()->orWhereKey((int) $get('prospect_id')))
                                ->orderBy('company_name')
                                ->pluck('company_name', 'id')
                                ->all())
                            ->searchable()
                            ->default(fn (): ?int => request()->integer('prospect') ?: null)
                            ->live()
                            ->required(fn (Get $get): bool => blank($get('workspace_id')))
                            ->hidden(fn (Get $get): bool => filled($get('workspace_id')) && blank($get('prospect_id')))
                            ->disabledOn('edit')
                            ->helperText(fn (string $operation): ?string => $operation === 'create' ? 'Or leave empty and choose an existing client.' : null),
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Client')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->searchable()
                            ->live()
                            ->required(fn (Get $get): bool => blank($get('prospect_id')))
                            ->hidden(fn (Get $get): bool => filled($get('prospect_id')) && blank($get('workspace_id')))
                            ->disabledOn('edit'),
                        TextInput::make('title')->required()->maxLength(200)->default('Digital marketing proposal'),
                        Select::make('currency')
                            ->options(InvoiceResource::Currencies)
                            ->default(fn (): string => BillingProfile::for(TenantContext::organization())->currency)
                            ->required()
                            ->selectablePlaceholder(false),
                        DatePicker::make('valid_until')
                            ->label('Valid until')
                            ->required()
                            ->default(fn (): string => CarbonImmutable::today(TenantContext::timezone())->addDays(30)->toDateString()),
                        DatePicker::make('starts_on')->label('Proposed start'),
                        Textarea::make('introduction')
                            ->rows(4)
                            ->maxLength(5000)
                            ->placeholder('What the client needs and how you will help.')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
                Section::make('Lines')
                    ->description('Monthly lines name a service from your catalogue: once the proposal is accepted, each becomes a service agreement. One-time lines go on an invoice. Amounts exclude tax.')
                    ->schema([
                        Repeater::make('lines')
                            ->relationship()
                            ->hiddenLabel()
                            ->orderColumn('position')
                            ->table([
                                TableColumn::make('Service')->width('14rem'),
                                TableColumn::make('Description'),
                                TableColumn::make('Charged')->width('9rem'),
                                TableColumn::make('Quantity')->width('7rem'),
                                TableColumn::make('Unit price')->width('10rem'),
                            ])
                            ->schema([
                                Select::make('service_id')
                                    ->options(fn (): array => Service::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all())
                                    ->live()
                                    ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                        $service = Service::query()->find($state);

                                        if ($service === null) {
                                            return;
                                        }

                                        if (blank($get('description'))) {
                                            $set('description', $service->name);
                                        }

                                        if (blank($get('unit_price')) && $service->default_monthly_fee !== null) {
                                            $set('unit_price', $service->default_monthly_fee);
                                        }
                                    })
                                    ->required(fn (Get $get): bool => self::isMonthly($get('frequency'))),
                                TextInput::make('description')->required()->maxLength(500),
                                Select::make('frequency')
                                    ->options(ChargeFrequency::class)
                                    ->default(ChargeFrequency::Monthly->value)
                                    ->required()
                                    ->live()
                                    ->selectablePlaceholder(false),
                                TextInput::make('quantity')->numeric()->required()->default(1)->minValue(0.01)->maxValue(99_999.99)->step(0.01),
                                TextInput::make('unit_price')->numeric()->required()->minValue(0)->maxValue(9_999_999_999.99)->step(0.01),
                            ])
                            ->minItems(1)
                            ->maxItems(50)
                            ->defaultItems(1)
                            ->addActionLabel('Add line'),
                    ]),
                Section::make('Terms')
                    ->schema([
                        Textarea::make('terms')
                            ->hiddenLabel()
                            ->rows(4)
                            ->maxLength(5000)
                            ->placeholder('Payment terms, notice period, what is not included…'),
                    ])
                    ->collapsible(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                ViewEntry::make('document')
                    ->hiddenLabel()
                    ->view('filament.infolists.proposal-document')
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'prospect']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')->searchable()->limit(50),
                TextColumn::make('client')
                    ->label('For')
                    ->state(fn (Proposal $record): string => $record->clientName()),
                TextColumn::make('monthly_total')->label('Monthly')->money(fn (Proposal $record): string => $record->currency, locale: 'en_IN')->sortable(),
                TextColumn::make('one_time_total')->label('One-time')->money(fn (Proposal $record): string => $record->currency, locale: 'en_IN')->sortable(),
                TextColumn::make('valid_until')->label('Valid until')->date('d M Y')->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (Proposal $record): string => $record->isExpired() ? 'Expired' : $record->status->getLabel())
                    ->color(fn (Proposal $record): string => $record->isExpired() ? 'warning' : $record->status->getColor()),
            ])
            ->filters([
                SelectFilter::make('status')->options(ProposalStatus::class),
                Filter::make('expired')->label('Expired')->toggle()->query(fn (Builder $query) => $query->expired()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function isMonthly(mixed $frequency): bool
    {
        return ($frequency instanceof ChargeFrequency ? $frequency : ChargeFrequency::tryFrom((string) $frequency)) === ChargeFrequency::Monthly;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProposals::route('/'),
            'create' => CreateProposal::route('/create'),
            'view' => ViewProposal::route('/{record}'),
            'edit' => EditProposal::route('/{record}/edit'),
        ];
    }
}
