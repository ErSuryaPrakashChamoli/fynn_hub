<?php

namespace App\Filament\Resources\AdSpendImports;

use App\Enums\Feature;
use App\Enums\ImportStatus;
use App\Filament\Resources\AdSpendImports\Pages\CreateAdSpendImport;
use App\Filament\Resources\AdSpendImports\Pages\ListAdSpendImports;
use App\Filament\Resources\AdSpendImports\Pages\ViewAdSpendImport;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Models\AdAccount;
use App\Models\AdSpendImport;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Spend exported from ad platforms, imported day by day and campaign by
 * campaign into an ad account.
 */
class AdSpendImportResource extends Resource
{
    protected static ?string $model = AdSpendImport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Spend imports';

    protected static ?string $modelLabel = 'spend import';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::PaidAds) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('ad_account_id')
                    ->label('Ad account')
                    ->options(fn (): array => AdAccount::query()->with('workspace')->where('is_active', true)->orderBy('name')->get()
                        ->mapWithKeys(fn (AdAccount $account): array => [$account->getKey() => "{$account->name} · {$account->workspace?->name} · {$account->currency}"])
                        ->all())
                    ->default(fn (): ?int => request()->integer('ad_account_id') ?: null)
                    ->required()
                    ->searchable(),
                FileUpload::make('file_path')
                    ->label('Spend export')
                    ->helperText('CSV or Excel (.xlsx) with one row per day and campaign (or ad set or ad: they are added up). Export it from Meta Ads Manager, Google Ads, LinkedIn or Microsoft Advertising with the day as a breakdown.')
                    ->disk(fn (): string => (string) config('fynnhub.imports.disk'))
                    ->directory(fn (): string => 'ad-spend-imports/'.TenantContext::id())
                    ->visibility('private')
                    ->acceptedFileTypes(LeadImportResource::AcceptedFileTypes)
                    ->mimeTypeMap(['csv' => 'text/csv', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                    ->maxSize(fn (): int => (int) config('fynnhub.imports.max_file_kilobytes'))
                    ->storeFileNamesIn('file_name')
                    ->preventFilePathTampering()
                    ->required()
                    ->columnSpanFull(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('adAccount.name')->label('Ad account'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('file_name')->label('File'),
                        TextEntry::make('date_from')->label('Days')->date('d M Y')->suffix(fn (AdSpendImport $record): string => $record->date_until === null ? '' : ' – '.$record->date_until->format('d M Y'))->placeholder('—'),
                        TextEntry::make('total_rows')->label('Rows'),
                        TextEntry::make('imported_rows')->label('Imported'),
                        TextEntry::make('failed_rows')->label('Not imported')->color(fn (AdSpendImport $record): ?string => $record->failed_rows > 0 ? 'danger' : null),
                        TextEntry::make('user.name')->label('Uploaded by')->placeholder('—'),
                        TextEntry::make('error')->color('danger')->placeholder('—')->columnSpanFull()->visible(fn (AdSpendImport $record): bool => filled($record->error)),
                    ])
                    ->columns(4),
                Section::make('Rows not imported')
                    ->visible(fn (AdSpendImport $record): bool => filled($record->errors))
                    ->description(fn (AdSpendImport $record): ?string => $record->failed_rows > count((array) $record->errors) ? 'The first '.count((array) $record->errors).' are listed.' : null)
                    ->schema([
                        RepeatableEntry::make('errors')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('row')->label('Row'),
                                TextEntry::make('message')->label('Problem')->columnSpan(3),
                            ])
                            ->columns(4),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['adAccount', 'user']))
            ->defaultSort('created_at', 'desc')
            ->columns(self::columns())
            ->filters([
                SelectFilter::make('status')->options(ImportStatus::class),
                SelectFilter::make('ad_account_id')->label('Ad account')->relationship('adAccount', 'name'),
            ]);
    }

    /**
     * @return list<TextColumn>
     */
    public static function columns(bool $withAccount = true): array
    {
        return array_values(array_filter([
            TextColumn::make('created_at')->label('Uploaded')->dateTime('d M Y, H:i')->sortable(),
            TextColumn::make('file_name')->label('File')->wrap()->searchable(),
            $withAccount ? TextColumn::make('adAccount.name')->label('Ad account') : null,
            TextColumn::make('status')->badge(),
            TextColumn::make('date_from')->label('Days')->date('d M')->suffix(fn (AdSpendImport $record): string => $record->date_until === null ? '' : ' – '.$record->date_until->format('d M Y'))->placeholder('—'),
            TextColumn::make('imported_rows')->label('Imported')->numeric(),
            TextColumn::make('failed_rows')->label('Not imported')->numeric()->color(fn (AdSpendImport $record): ?string => $record->failed_rows > 0 ? 'danger' : null),
        ]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdSpendImports::route('/'),
            'create' => CreateAdSpendImport::route('/create'),
            'view' => ViewAdSpendImport::route('/{record}'),
        ];
    }
}
