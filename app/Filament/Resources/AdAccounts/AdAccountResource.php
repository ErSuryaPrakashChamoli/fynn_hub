<?php

namespace App\Filament\Resources\AdAccounts;

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Enums\Feature;
use App\Filament\Resources\AdAccounts\Pages\CreateAdAccount;
use App\Filament\Resources\AdAccounts\Pages\EditAdAccount;
use App\Filament\Resources\AdAccounts\Pages\ListAdAccounts;
use App\Filament\Resources\AdAccounts\Pages\ViewAdAccount;
use App\Filament\Resources\AdAccounts\RelationManagers\ImportsRelationManager;
use App\Filament\Resources\AdAccounts\RelationManagers\SpendRelationManager;
use App\Filament\Resources\AdSpendImports\AdSpendImportResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\AdAccount;
use App\Models\MetaConnection;
use App\Services\Ads\MetaAdsInsightsSync;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Each client's ad accounts, the source of their spend, and that spend.
 */
class AdAccountResource extends Resource
{
    protected static ?string $model = AdAccount::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyRupee;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Ad accounts';

    protected static ?string $modelLabel = 'ad account';

    /**
     * Currencies ad platforms report in that clients commonly use.
     *
     * @var list<string>
     */
    public const array Currencies = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'SGD', 'AUD', 'CAD'];

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::PaidAds) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                    ->disabledOn('edit'),
                Select::make('platform')->options(AdPlatform::class)->required()->live()->disabledOn('edit'),
                TextInput::make('name')->required()->maxLength(150),
                TextInput::make('external_id')
                    ->label('Account ID')
                    ->maxLength(100)
                    ->helperText('As the platform shows it, e.g. act_1234567890 or 123-456-7890.')
                    ->required(fn (Get $get): bool => self::isApi($get('source'))),
                Select::make('currency')
                    ->options(array_combine(self::Currencies, self::Currencies))
                    ->default('INR')
                    ->required()
                    ->helperText('The currency the platform reports spend in.'),
                Select::make('source')
                    ->label('Spend comes from')
                    ->options(fn (Get $get): array => self::sourceOptions($get('platform')))
                    ->default(AdDataSource::Import->value)
                    ->required()
                    ->live(),
                Select::make('meta_connection_id')
                    ->label('Meta Business token')
                    ->options(fn (): array => MetaConnection::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                    ->visible(fn (Get $get): bool => self::isApi($get('source')))
                    ->required(fn (Get $get): bool => self::isApi($get('source')))
                    ->helperText('The token needs the ads_read permission.'),
                Toggle::make('is_active')->label('Active')->default(true)->visibleOn('edit'),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('platform'),
                        TextEntry::make('external_id')->label('Account ID')->placeholder('—'),
                        TextEntry::make('currency'),
                        TextEntry::make('source')->label('Spend comes from'),
                        TextEntry::make('last_synced_at')->label('Last read from Meta')->dateTime('d M Y, H:i')->placeholder('—'),
                        TextEntry::make('last_sync_error')->label('Last problem')->color('danger')->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace')->withSum(['snapshots as spend_30_days' => fn (Builder $snapshots) => $snapshots->whereDate('date', '>=', today()->subDays(29)->toDateString())], 'spend'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (AdAccount $record): ?string => $record->external_id),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('platform')->badge()->color('gray'),
                TextColumn::make('source')->label('Spend from')->description(fn (AdAccount $record): ?string => $record->last_sync_error),
                TextColumn::make('spend_30_days')->label('Spend, last 30 days')->numeric(2)->prefix(fn (AdAccount $record): string => $record->currency.' ')->placeholder('—'),
                TextColumn::make('is_active')->label('Status')->badge()->formatStateUsing(fn (bool $state): string => $state ? 'Active' : 'Off')->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('platform')->options(AdPlatform::class),
            ])
            ->recordActions([
                ViewAction::make(),
                ActionGroup::make([
                    EditAction::make(),
                    self::importAction(),
                    self::syncAction(),
                ]),
            ]);
    }

    public static function importAction(): Action
    {
        return Action::make('importSpend')
            ->label('Import spend')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->visible(fn (AdAccount $record): bool => $record->is_active && AdSpendImportResource::canCreate())
            ->url(fn (AdAccount $record): string => AdSpendImportResource::getUrl('create', ['ad_account_id' => $record->getKey()]));
    }

    public static function syncAction(): Action
    {
        return Action::make('syncSpend')
            ->label('Read spend from Meta')
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize('update')
            ->visible(fn (AdAccount $record): bool => $record->is_active && $record->source === AdDataSource::MetaApi)
            ->action(function (AdAccount $record): void {
                $today = CarbonImmutable::now(TenantContext::organization()?->timezone ?? (string) config('app.timezone'))->startOfDay();
                $stored = app(MetaAdsInsightsSync::class)->sync($record, $today->subDays(29), $today);

                $stored === null
                    ? Notification::make()->title('Spend could not be read')->body($record->last_sync_error)->danger()->send()
                    : Notification::make()->title("{$stored} campaign days read")->success()->send();
            });
    }

    /**
     * @return array<string, string>
     */
    public static function sourceOptions(mixed $platform): array
    {
        $platform = $platform instanceof AdPlatform ? $platform : AdPlatform::tryFrom((string) $platform);
        $sources = $platform === AdPlatform::Meta ? AdDataSource::cases() : [AdDataSource::Import];

        return collect($sources)->mapWithKeys(fn (AdDataSource $source): array => [$source->value => $source->getLabel()])->all();
    }

    private static function isApi(mixed $source): bool
    {
        return ($source instanceof AdDataSource ? $source : AdDataSource::tryFrom((string) $source)) === AdDataSource::MetaApi;
    }

    public static function getRelations(): array
    {
        return [
            'spend' => SpendRelationManager::class,
            'imports' => ImportsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdAccounts::route('/'),
            'create' => CreateAdAccount::route('/create'),
            'view' => ViewAdAccount::route('/{record}'),
            'edit' => EditAdAccount::route('/{record}/edit'),
        ];
    }
}
