<?php

namespace App\Filament\Resources\SocialAccounts;

use App\Enums\AnalysisKind;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\SocialAccounts\Pages\CreateSocialAccount;
use App\Filament\Resources\SocialAccounts\Pages\EditSocialAccount;
use App\Filament\Resources\SocialAccounts\Pages\ListSocialAccounts;
use App\Filament\Support\AnalysisAction;
use App\Filament\Support\DomainRules;
use App\Models\GoogleConnection;
use App\Models\MetaPage;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Analysis\AnalysisFigures;
use App\Services\Analysis\AnalysisSources;
use App\Services\Google\GoogleBusinessProfile;
use App\Services\Platform\Entitlements;
use App\Services\Social\SocialAccountManager;
use App\Services\Social\SocialInsights;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * The places each client's content is posted: posted by hand, or
 * automatically through a connected Meta Page (Facebook and Instagram) or,
 * for a Google Business Profile location, a connected Google account.
 * Automatic accounts are checked daily; one that cannot post needs
 * attention and raises an alert.
 */
class SocialAccountResource extends Resource
{
    protected static ?string $model = SocialAccount::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAtSymbol;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Social accounts';

    protected static ?string $modelLabel = 'social account';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::SocialPublishing) && parent::canAccess();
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
                    ->live()
                    ->disabledOn('edit'),
                Select::make('platform')
                    ->options(SocialPlatform::class)
                    ->required()
                    ->live()
                    ->disabledOn('edit'),
                Select::make('publisher')
                    ->label('Posted')
                    ->options(fn (Get $get): array => self::publisherOptions($get('platform')))
                    ->default(PublisherKind::Manual->value)
                    ->required()
                    ->live()
                    ->disabledOn('edit')
                    ->helperText('Automatic posting needs a Meta Page connected to this client or, for a Google Business Profile location, a connected Google account.'),
                Select::make('meta_page_id')
                    ->label('Meta Page')
                    ->options(fn (Get $get): array => self::pageOptions($get('workspace_id'), $get('platform')))
                    ->visible(fn (Get $get): bool => self::publishesThrough($get('publisher'), PublisherKind::MetaGraph))
                    ->required(fn (Get $get): bool => self::publishesThrough($get('publisher'), PublisherKind::MetaGraph))
                    ->disabledOn('edit'),
                Select::make('google_connection_id')
                    ->label('Google account')
                    ->options(fn (): array => GoogleConnection::optionsFor(GoogleConnection::BusinessProfileScope))
                    ->helperText('Connected under Integrations → Google accounts; it must be an owner or manager of the profile.')
                    ->visible(fn (Get $get): bool => self::publishesThrough($get('publisher'), PublisherKind::GoogleBusinessProfile))
                    ->required(fn (Get $get): bool => self::publishesThrough($get('publisher'), PublisherKind::GoogleBusinessProfile))
                    ->live()
                    ->disabledOn('edit'),
                Select::make('google_location')
                    ->label('Location')
                    ->options(fn (Get $get): array => GoogleBusinessProfile::forForm($get('google_connection_id'))['locations'])
                    ->searchable()
                    ->helperText(fn (Get $get): ?string => GoogleBusinessProfile::forForm($get('google_connection_id'))['error'])
                    ->visible(fn (Get $get, string $operation): bool => $operation === 'create' && self::publishesThrough($get('publisher'), PublisherKind::GoogleBusinessProfile))
                    ->required(fn (Get $get): bool => self::publishesThrough($get('publisher'), PublisherKind::GoogleBusinessProfile)),
                TextInput::make('name')->required()->maxLength(150)->helperText('How the team recognises it, e.g. "Acme Instagram".'),
                TextInput::make('handle')->maxLength(150)->prefix('@'),
                TextInput::make('external_id')
                    ->label(fn (Get $get): string => self::publishesThrough($get('publisher'), PublisherKind::GoogleBusinessProfile) ? 'Location' : 'Profile link or id')
                    ->maxLength(255)
                    ->visible(fn (Get $get, string $operation): bool => self::publishesThrough($get('publisher'), PublisherKind::Manual)
                        || ($operation === 'edit' && self::publishesThrough($get('publisher'), PublisherKind::GoogleBusinessProfile)))
                    ->disabledOn('edit'),
                TextInput::make('daily_limit')
                    ->label('Posts per day at most')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(100)
                    ->helperText('Empty: the platform\'s own limit.'),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['workspace', 'latestInsight']))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (SocialAccount $record): ?string => filled($record->handle) ? '@'.$record->handle : null),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('platform')->badge(),
                TextColumn::make('publisher')->label('Posted')->badge(),
                TextColumn::make('status')->badge()->description(fn (SocialAccount $record): ?string => $record->last_error),
                TextColumn::make('latestInsight.followers')
                    ->label('Followers')
                    ->numeric()
                    ->placeholder('—')
                    ->description(fn (SocialAccount $record): ?string => $record->latestInsight === null ? null : ucfirst($record->latestInsight->source->describe($record->platform)).' · '.$record->latestInsight->as_of->format('j M')),
                TextColumn::make('last_checked_at')->label('Checked')->since()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('platform')->options(SocialPlatform::class),
                SelectFilter::make('status')->options(SocialAccountStatus::class),
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([
                    self::insightsAction(),
                    self::analyseAction(),
                    self::recordFollowersAction(),
                    self::checkAction(),
                    self::disableAction(),
                    self::enableAction(),
                ]),
            ]);
    }

    /**
     * The account over the last 30 days: followers, posts and their newest
     * figures, and the best posts, each with its source and day.
     */
    public static function insightsAction(): Action
    {
        return Action::make('insights')
            ->label('Insights')
            ->icon(Heroicon::OutlinedPresentationChartLine)
            ->color('gray')
            ->authorize('view')
            ->modalHeading(fn (SocialAccount $record): string => "{$record->name}: last 30 days")
            ->modalContent(function (SocialAccount $record) {
                $until = CarbonImmutable::now(TenantContext::timezone())->endOfDay();

                return view('filament.social.account-insights', [
                    'account' => $record,
                    'summary' => app(SocialInsights::class)->accountSummary($record, $until->subDays(29)->startOfDay(), $until),
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * An AI draft about the posts of the last 90 days: enough of them to
     * compare.
     */
    public static function analyseAction(): Action
    {
        return AnalysisAction::make(
            AnalysisKind::Posts,
            function (SocialAccount $record): AnalysisFigures {
                $until = CarbonImmutable::now(TenantContext::timezone())->endOfDay();

                return app(AnalysisSources::class)->posts($record, $until->subDays(89)->startOfDay(), $until);
            },
            'the client\'s and the account\'s names, the account\'s totals for the last 90 days, and each post\'s format, title, text, time and figures',
        )->label('Analyse posts with AI');
    }

    /**
     * A follower count a member reads from the platform, for accounts the
     * sync does not read.
     */
    public static function recordFollowersAction(): Action
    {
        return Action::make('recordFollowers')
            ->label('Record followers')
            ->icon(Heroicon::OutlinedUserGroup)
            ->color('gray')
            ->authorize('update')
            ->fillForm(fn (): array => ['as_of' => CarbonImmutable::today(TenantContext::timezone())->toDateString()])
            ->schema([
                DatePicker::make('as_of')->label('As of')->required()->maxDate(fn (): string => CarbonImmutable::today(TenantContext::timezone())->toDateString()),
                TextInput::make('followers')->numeric()->integer()->minValue(0)->required(),
                TextInput::make('note')->maxLength(500),
            ])
            ->action(function (SocialAccount $record, array $data): void {
                DomainRules::attempt(fn () => app(SocialInsights::class)->recordAccount($record, $data, self::user()));
                Notification::make()->title('Followers recorded')->success()->send();
            });
    }

    public static function checkAction(): Action
    {
        return Action::make('check')
            ->label('Check now')
            ->icon(Heroicon::OutlinedSignal)
            ->authorize('update')
            ->visible(fn (SocialAccount $record): bool => $record->status !== SocialAccountStatus::Disabled)
            ->action(function (SocialAccount $record): void {
                $status = app(SocialAccountManager::class)->check($record);
                $notification = Notification::make()->title("{$record->name}: {$status->getLabel()}");

                ($status === SocialAccountStatus::Active ? $notification->success() : $notification->warning()->body($record->last_error))->send();
            });
    }

    public static function disableAction(): Action
    {
        return Action::make('disable')
            ->icon(Heroicon::OutlinedPause)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (SocialAccount $record): bool => $record->status !== SocialAccountStatus::Disabled)
            ->requiresConfirmation()
            ->modalDescription('Posts already scheduled on it will fail until it is enabled again.')
            ->action(function (SocialAccount $record): void {
                DomainRules::attempt(fn () => app(SocialAccountManager::class)->disable($record, self::user()));
                Notification::make()->title('Disabled')->success()->send();
            });
    }

    public static function enableAction(): Action
    {
        return Action::make('enable')
            ->icon(Heroicon::OutlinedPlay)
            ->authorize('update')
            ->visible(fn (SocialAccount $record): bool => $record->status === SocialAccountStatus::Disabled)
            ->action(function (SocialAccount $record): void {
                DomainRules::attempt(fn () => app(SocialAccountManager::class)->enable($record, self::user()));
                Notification::make()->title("Enabled: {$record->refresh()->status->getLabel()}")->success()->send();
            });
    }

    /**
     * @return array<string, string>
     */
    public static function publisherOptions(mixed $platform): array
    {
        $platform = $platform instanceof SocialPlatform ? $platform : SocialPlatform::tryFrom((string) $platform);
        $kinds = match (true) {
            $platform?->isMeta() === true => [PublisherKind::Manual, PublisherKind::MetaGraph],
            $platform === SocialPlatform::GoogleBusiness && Auth::user() instanceof User && Auth::user()->hasPermission(Permission::ManageIntegrations) => [PublisherKind::Manual, PublisherKind::GoogleBusinessProfile],
            default => [PublisherKind::Manual],
        };

        return collect($kinds)->mapWithKeys(fn (PublisherKind $kind): array => [$kind->value => $kind->getLabel()])->all();
    }

    /**
     * The client's connected Meta Pages; for Instagram, those with a linked
     * Instagram account.
     *
     * @return array<int, string>
     */
    public static function pageOptions(mixed $workspaceId, mixed $platform): array
    {
        if (blank($workspaceId)) {
            return [];
        }

        $platform = $platform instanceof SocialPlatform ? $platform : SocialPlatform::tryFrom((string) $platform);

        return MetaPage::query()
            ->where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->when($platform === SocialPlatform::Instagram, fn ($query) => $query->whereNotNull('instagram_account_id'))
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (MetaPage $page): array => [$page->getKey() => $platform === SocialPlatform::Instagram && filled($page->instagram_username) ? "{$page->name} (@{$page->instagram_username})" : $page->name])
            ->all();
    }

    private static function publishesThrough(mixed $publisher, PublisherKind $kind): bool
    {
        return ($publisher instanceof PublisherKind ? $publisher : PublisherKind::tryFrom((string) $publisher)) === $kind;
    }

    private static function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSocialAccounts::route('/'),
            'create' => CreateSocialAccount::route('/create'),
            'edit' => EditSocialAccount::route('/{record}/edit'),
        ];
    }
}
