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
use App\Models\AdPlatformConnection;
use App\Models\GoogleConnection;
use App\Models\MetaConnection;
use App\Services\Ads\AdSpendSyncs;
use App\Services\Ads\GoogleAdsSpendSync;
use App\Services\Ads\LinkedInAdsSpendSync;
use App\Services\Ads\MicrosoftAdsSpendSync;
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
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Each client's ad accounts, the source of their spend, and that spend.
 * Spend comes from imports, or from the Meta Marketing API through a Meta
 * Business token, the Google Ads API through a Google account connected
 * with Google Ads access, the LinkedIn Marketing API through a connected
 * LinkedIn member, or the Microsoft Advertising API through a connected
 * Microsoft Advertising user.
 */
class AdAccountResource extends Resource
{
    /**
     * The sources read through a connected ad platform user.
     *
     * @var list<AdDataSource>
     */
    private const array UserSources = [AdDataSource::LinkedInApi, AdDataSource::MicrosoftApi];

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
                    ->helperText('As the platform shows it, e.g. act_1234567890, 123-456-7890 or 508123456.')
                    ->required(fn (Get $get): bool => self::source($get('source'))?->isApi() === true),
                Select::make('currency')
                    ->options(array_combine(self::Currencies, self::Currencies))
                    ->default(fn (): string => TenantContext::currency())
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
                    ->visible(fn (Get $get): bool => self::source($get('source')) === AdDataSource::MetaApi)
                    ->required(fn (Get $get): bool => self::source($get('source')) === AdDataSource::MetaApi)
                    ->helperText('The token needs the ads_read permission.'),
                Select::make('google_connection_id')
                    ->label('Google account')
                    ->options(fn (): array => GoogleConnection::optionsFor(GoogleConnection::AdsScope))
                    ->visible(fn (Get $get): bool => self::source($get('source')) === AdDataSource::GoogleAdsApi)
                    ->required(fn (Get $get): bool => self::source($get('source')) === AdDataSource::GoogleAdsApi)
                    ->helperText('Connected under Integrations → Google accounts with Google Ads access, and able to see this account in Google Ads.'),
                TextInput::make('login_customer_id')
                    ->label('Manager account ID')
                    ->maxLength(12)
                    ->visible(fn (Get $get): bool => self::source($get('source')) === AdDataSource::GoogleAdsApi)
                    ->helperText('Only when the Google account reaches this account through a manager account, e.g. 987-654-3210.'),
                Select::make('ad_platform_connection_id')
                    ->label(fn (Get $get): string => self::source($get('source')) === AdDataSource::MicrosoftApi ? 'Microsoft Advertising user' : 'LinkedIn member')
                    ->options(fn (Get $get): array => in_array(self::source($get('source')), self::UserSources, true) ? AdPlatformConnection::optionsFor(self::source($get('source'))->platform()) : [])
                    ->visible(fn (Get $get): bool => in_array(self::source($get('source')), self::UserSources, true))
                    ->required(fn (Get $get): bool => in_array(self::source($get('source')), self::UserSources, true))
                    ->helperText(fn (Get $get): string => self::source($get('source')) === AdDataSource::MicrosoftApi
                        ? 'Connected under Integrations → Ad platform accounts, with access to this account in Microsoft Advertising.'
                        : 'Connected under Integrations → Ad platform accounts, with a role on this ad account in Campaign Manager.'),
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
                        TextEntry::make('read_through')->label('Read through')
                            ->state(fn (AdAccount $record): ?string => match ($record->source) {
                                AdDataSource::MetaApi => $record->metaConnection?->name,
                                AdDataSource::GoogleAdsApi => $record->googleConnection?->label().(filled($record->login_customer_id) ? ', manager account '.$record->login_customer_id : ''),
                                AdDataSource::LinkedInApi, AdDataSource::MicrosoftApi => $record->adPlatformConnection?->label(),
                                AdDataSource::Import => null,
                            })
                            ->placeholder('—'),
                        TextEntry::make('last_synced_at')->label('Last read from the platform')->dateTime('d M Y, H:i')->placeholder('—'),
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
            ->label(fn (AdAccount $record): string => 'Read spend from '.$record->platform->shortName())
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize('update')
            ->visible(fn (AdAccount $record): bool => $record->is_active && $record->source->isApi())
            ->action(function (AdAccount $record): void {
                $today = CarbonImmutable::now(TenantContext::organization()?->timezone ?? (string) config('app.timezone'))->startOfDay();
                $stored = app(AdSpendSyncs::class)->sync($record, $today->subDays(29), $today);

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

        return collect(AdDataSource::for($platform))->mapWithKeys(fn (AdDataSource $source): array => [$source->value => $source->getLabel()])->all();
    }

    /**
     * The account's source and the connection it is read through, checked:
     * the source must suit the platform, and its token or Google account
     * must be usable. A Google customer ID is kept as Google shows it.
     *
     * @param  array<string, mixed>  $data
     * @return array{source: AdDataSource, external_id: ?string, meta_connection_id: ?int, google_connection_id: ?int, login_customer_id: ?string, ad_platform_connection_id: ?int}
     *
     * @throws ValidationException
     */
    public static function sourceSettings(array $data, AdPlatform $platform): array
    {
        $source = self::source($data['source'] ?? null);
        $externalId = filled($data['external_id'] ?? null) ? trim((string) $data['external_id']) : null;

        if ($source === null || ! in_array($source, AdDataSource::for($platform), true)) {
            throw ValidationException::withMessages(['data.source' => 'Choose where this account\'s spend comes from.']);
        }

        if ($source === AdDataSource::MetaApi && ! MetaConnection::query()->whereKey($data['meta_connection_id'] ?? null)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['data.meta_connection_id' => 'Choose an active Meta Business token.']);
        }

        $loginCustomerId = null;

        if ($source === AdDataSource::GoogleAdsApi) {
            $customerId = GoogleAdsSpendSync::digits($externalId);
            $loginCustomerId = GoogleAdsSpendSync::digits($data['login_customer_id'] ?? null) ?: null;
            $problems = array_filter([
                'data.google_connection_id' => GoogleConnection::query()->whereKey($data['google_connection_id'] ?? null)->first()?->isUsable(GoogleConnection::AdsScope) === true
                    ? null : 'Choose a Google account connected with Google Ads access.',
                'data.external_id' => strlen($customerId) === 10 ? null : 'The customer ID is the 10-digit number at the top of Google Ads, such as 123-456-7890.',
                'data.login_customer_id' => $loginCustomerId === null || strlen($loginCustomerId) === 10 ? null : 'The manager account ID is the 10-digit number of the manager account, such as 987-654-3210.',
            ]);

            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }

            $externalId = substr($customerId, 0, 3).'-'.substr($customerId, 3, 3).'-'.substr($customerId, 6);
        }

        if ($source === AdDataSource::LinkedInApi) {
            $accountId = LinkedInAdsSpendSync::accountId($externalId);
            $problems = array_filter([
                'data.ad_platform_connection_id' => AdPlatformConnection::query()->whereKey($data['ad_platform_connection_id'] ?? null)->first()?->isUsable(AdPlatform::LinkedIn) === true
                    ? null : 'Choose a LinkedIn member connected under Integrations → Ad platform accounts.',
                'data.external_id' => $accountId !== '' ? null : 'The ad account ID is the number Campaign Manager shows next to the account name, such as 508123456.',
            ]);

            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }

            $externalId = $accountId;
        }

        if ($source === AdDataSource::MicrosoftApi) {
            $problems = array_filter([
                'data.ad_platform_connection_id' => AdPlatformConnection::query()->whereKey($data['ad_platform_connection_id'] ?? null)->first()?->isUsable(AdPlatform::Microsoft) === true
                    ? null : 'Choose a Microsoft Advertising user connected under Integrations → Ad platform accounts.',
                'data.external_id' => MicrosoftAdsSpendSync::accountId($externalId) !== '' ? null : 'The account ID is the number in the aid= part of the Microsoft Advertising address, such as 180123456 (not the account number, such as F123ABCD).',
            ]);

            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }
        }

        return [
            'source' => $source,
            'external_id' => $externalId,
            'meta_connection_id' => $source === AdDataSource::MetaApi ? (int) $data['meta_connection_id'] : null,
            'google_connection_id' => $source === AdDataSource::GoogleAdsApi ? (int) $data['google_connection_id'] : null,
            'login_customer_id' => $loginCustomerId,
            'ad_platform_connection_id' => in_array($source, self::UserSources, true) ? (int) $data['ad_platform_connection_id'] : null,
        ];
    }

    private static function source(mixed $source): ?AdDataSource
    {
        return $source instanceof AdDataSource ? $source : AdDataSource::tryFrom((string) $source);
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
