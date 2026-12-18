<?php

namespace App\Filament\Resources\ReputationSources;

use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\ReputationPlatform;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Resources\ReputationItems\ReputationItemResource;
use App\Filament\Resources\ReputationSources\Pages\ManageReputationSources;
use App\Filament\Support\DomainRules;
use App\Jobs\ImportGoogleReviews;
use App\Jobs\ImportMetaComments;
use App\Models\GoogleConnection;
use App\Models\ReputationSource;
use App\Models\User;
use App\Services\Google\GoogleBusinessProfile;
use App\Services\Google\GoogleBusinessReviews;
use App\Services\Meta\MetaComments;
use App\Services\Platform\Entitlements;
use App\Services\Reputation\ReputationImporter;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * Where each client is reviewed or mentioned. Reviews come in by hand or
 * from the platform's export; a Google Business Profile source can also
 * read its location's reviews from Google every hour, through a connected
 * Google account, and a Facebook or Instagram source its comments and
 * mentions through one of the client's connected Meta Pages. A listening
 * source takes a listening tool's export, and
 * the mentions the listening provider finds once one is chosen.
 */
class ReputationSourceResource extends Resource
{
    protected static ?string $model = ReputationSource::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 17;

    protected static ?string $navigationLabel = 'Review sources';

    protected static ?string $modelLabel = 'review source';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Reputation) && parent::canAccess();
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
                Select::make('platform')->options(ReputationPlatform::class)->required()->disabledOn('edit'),
                TextInput::make('name')
                    ->required()
                    ->maxLength(150)
                    ->placeholder('e.g. Pune branch')
                    ->rules([
                        fn (Get $get, ?ReputationSource $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                            $platform = $get('platform') instanceof ReputationPlatform ? $get('platform')->value : (string) $get('platform');
                            $isTaken = ReputationSource::query()
                                ->where('workspace_id', $record?->workspace_id ?? $get('workspace_id'))
                                ->where('platform', $record?->platform->value ?? $platform)
                                ->where('name', trim((string) $value))
                                ->when($record !== null, fn (Builder $query): Builder => $query->whereKeyNot($record?->getKey()))
                                ->exists();

                            if ($isTaken) {
                                $fail('This client already has a source with this name on the platform.');
                            }
                        },
                    ]),
                TextInput::make('url')->label('Link')->url()->maxLength(500)->helperText('The profile, listing or search the reviews come from.'),
                Toggle::make('is_active')->label('Active')->default(true)->visibleOn('edit'),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'metaPage'])->withCount('items')->withAvg('items', 'rating'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (ReputationSource $record): string => $record->platform->getLabel())
                    ->url(fn (ReputationSource $record): ?string => $record->url, shouldOpenInNewTab: true),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('items_count')->label('Items')->numeric(),
                TextColumn::make('items_avg_rating')->label('Average rating')->numeric(decimalPlaces: 1)->suffix(' ★')->placeholder('—'),
                TextColumn::make('gbp_location_title')
                    ->label('Read from Google')
                    ->state(fn (ReputationSource $record): ?string => $record->importsGoogleReviews() ? ($record->gbp_location_title ?? $record->gbp_location) : null)
                    ->description(fn (ReputationSource $record): ?string => match (true) {
                        ! $record->importsGoogleReviews() => null,
                        filled($record->gbp_last_error) => $record->gbp_last_error,
                        $record->gbp_imported_at !== null => 'Last read '.$record->gbp_imported_at->timezone(TenantContext::timezone())->format('d M Y, H:i'),
                        default => 'Not read yet',
                    })
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('metaPage.name')
                    ->label('Read from Meta')
                    ->state(fn (ReputationSource $record): ?string => match (true) {
                        ! $record->importsMetaComments() => null,
                        $record->platform === ReputationPlatform::Instagram && filled($record->metaPage?->instagram_username) => '@'.$record->metaPage->instagram_username,
                        default => $record->metaPage?->name,
                    })
                    ->description(fn (ReputationSource $record): ?string => match (true) {
                        ! $record->importsMetaComments() => null,
                        filled($record->meta_last_error) => $record->meta_last_error,
                        $record->meta_imported_at !== null => 'Last read '.$record->meta_imported_at->timezone(TenantContext::timezone())->format('d M Y, H:i'),
                        default => 'Not read yet',
                    })
                    ->placeholder('—')
                    ->wrap(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('platform')->options(ReputationPlatform::class),
            ])
            ->recordActions([
                Action::make('items')
                    ->label('Reviews')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->url(fn (ReputationSource $record): string => ReputationItemResource::getUrl('index', ['filters' => ['reputation_source_id' => ['value' => $record->getKey()]]])),
                self::importAction(),
                EditAction::make(),
                ActionGroup::make([
                    self::connectGoogleAction(),
                    self::readGoogleAction(),
                    self::disconnectGoogleAction(),
                ])->label('Google')->icon(Heroicon::OutlinedGlobeAlt)->button()->color('gray'),
                ActionGroup::make([
                    self::connectMetaAction(),
                    self::readMetaAction(),
                    self::disconnectMetaAction(),
                ])->label('Meta')->icon(Heroicon::OutlinedChatBubbleOvalLeftEllipsis)->button()->color('gray'),
            ])
            ->emptyStateHeading('No review sources yet')
            ->emptyStateDescription('Add where each client is reviewed or mentioned, then import the platform\'s export or add reviews by hand.');
    }

    public static function importAction(): Action
    {
        return Action::make('import')
            ->label('Import')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->authorize('update')
            ->visible(fn (ReputationSource $record): bool => $record->is_active)
            ->modalDescription('A CSV or Excel export of reviews or mentions: a text column ("Review", "Comment") or a rating column ("Rating", "Stars"); the reviewer, date, link and review ID when present, and, from a listening tool, where each mention was posted ("Source", "Platform"). Mentions are matched to the client\'s tracked hashtags, handles and competitors. Rows already imported are skipped.')
            ->schema([
                FileUpload::make('file')
                    ->label('Export file')
                    ->disk(fn (): string => (string) config('fynnhub.imports.disk'))
                    ->directory(fn (): string => 'reputation/'.TenantContext::id())
                    ->visibility('private')
                    ->acceptedFileTypes(LeadImportResource::AcceptedFileTypes)
                    ->maxSize(fn (): int => (int) config('fynnhub.imports.max_file_kilobytes'))
                    ->storeFileNamesIn('file_name')
                    ->preventFilePathTampering()
                    ->required(),
            ])
            ->action(function (ReputationSource $record, array $data): void {
                $user = Filament::auth()->user();
                assert($user instanceof User);
                $disk = Storage::disk((string) config('fynnhub.imports.disk'));

                try {
                    $result = DomainRules::attempt(fn (): array => app(ReputationImporter::class)->import($record, $disk->path((string) $data['file']), (string) ($data['file_name'] ?? $data['file']), $user));
                } finally {
                    $disk->delete((string) $data['file']);
                }

                $notification = Notification::make()
                    ->title("{$result['imported']} imported")
                    ->body(collect([
                        $result['duplicates'] > 0 ? "{$result['duplicates']} already recorded." : null,
                        $result['failed'] > 0 ? "{$result['failed']} rows not imported: ".collect($result['errors'])->take(3)->map(fn (array $error): string => "row {$error['row']}: {$error['message']}")->implode('; ') : null,
                    ])->filter()->implode(' '));
                ($result['failed'] > 0 ? $notification->warning() : $notification->success())->send();
            });
    }

    /**
     * Reads the source's reviews from a Google Business Profile location
     * from now on. Choosing the account and location needs permission to
     * manage integrations: the account sees every client's locations.
     */
    public static function connectGoogleAction(): Action
    {
        return Action::make('connectGoogle')
            ->label(fn (ReputationSource $record): string => $record->importsGoogleReviews() ? 'Change the Google location' : 'Read reviews from Google')
            ->icon(Heroicon::OutlinedLink)
            ->authorize(fn (ReputationSource $record): bool => Gate::allows('update', $record) && Gate::allows(Permission::ManageIntegrations->value))
            ->visible(fn (ReputationSource $record): bool => $record->platform === ReputationPlatform::Google && $record->is_active)
            ->modalDescription('FLI reads the location\'s reviews every hour as the Google account: new reviews, reviews changed on Google, and replies posted there. The reviews of the last 90 days are read at once. An approved reply can then be posted to Google from the review.')
            ->fillForm(fn (ReputationSource $record): array => ['google_connection_id' => $record->google_connection_id, 'gbp_location' => $record->gbp_location])
            ->schema([
                Select::make('google_connection_id')
                    ->label('Google account')
                    ->options(fn (): array => GoogleConnection::optionsFor(GoogleConnection::BusinessProfileScope))
                    ->helperText('Connected under Integrations → Google accounts; it must be an owner or manager of the profile.')
                    ->required()
                    ->live(),
                Select::make('gbp_location')
                    ->label('Location')
                    ->options(fn (Get $get): array => GoogleBusinessProfile::forForm($get('google_connection_id'))['locations'])
                    ->searchable()
                    ->required()
                    ->helperText(fn (Get $get): ?string => GoogleBusinessProfile::forForm($get('google_connection_id'))['error']),
            ])
            ->action(function (ReputationSource $record, array $data): void {
                DomainRules::attempt(fn (): ReputationSource => app(GoogleBusinessReviews::class)->connect(
                    $record,
                    filled($data['google_connection_id'] ?? null) ? (int) $data['google_connection_id'] : null,
                    $data['gbp_location'] ?? null,
                ));

                Notification::make()->title('Reading reviews from Google')->body('The reviews of the last 90 days are being read; then every hour.')->success()->send();
            });
    }

    public static function readGoogleAction(): Action
    {
        return Action::make('readGoogle')
            ->label('Read reviews now')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->authorize('update')
            ->visible(fn (ReputationSource $record): bool => $record->importsGoogleReviews() && $record->is_active)
            ->action(function (ReputationSource $record): void {
                ImportGoogleReviews::dispatch($record->getKey());

                Notification::make()->title('Reading reviews from Google')->body('New reviews appear in a few minutes.')->success()->send();
            });
    }

    public static function disconnectGoogleAction(): Action
    {
        return Action::make('disconnectGoogle')
            ->label('Stop reading from Google')
            ->icon(Heroicon::OutlinedXCircle)
            ->authorize('update')
            ->visible(fn (ReputationSource $record): bool => $record->importsGoogleReviews())
            ->requiresConfirmation()
            ->modalDescription('FLI stops reading the location. Reviews already read stay.')
            ->action(function (ReputationSource $record): void {
                app(GoogleBusinessReviews::class)->disconnect($record);

                Notification::make()->title('Reviews are no longer read from Google')->success()->send();
            });
    }

    /**
     * Reads a Facebook or Instagram source's comments and mentions through
     * one of the client's connected Meta Pages from now on. Choosing the
     * Page needs permission to manage integrations, as the Page's access is
     * used.
     */
    public static function connectMetaAction(): Action
    {
        return Action::make('connectMeta')
            ->label(fn (ReputationSource $record): string => $record->importsMetaComments() ? 'Change the Meta Page' : 'Read comments from '.$record->platform->getLabel())
            ->icon(Heroicon::OutlinedLink)
            ->authorize(fn (ReputationSource $record): bool => Gate::allows('update', $record) && Gate::allows(Permission::ManageIntegrations->value))
            ->visible(fn (ReputationSource $record): bool => MetaComments::reads($record->platform) && $record->is_active)
            ->modalDescription(fn (ReputationSource $record): string => $record->platform === ReputationPlatform::Instagram
                ? 'FLI reads, every hour, the comments on the account\'s posts of the last '.config('fynnhub.meta.comment_days').' days and posts in which others tagged it, as the Page the account is linked to. A reply the account posts counts as the response; an approved reply can be posted from FLI.'
                : 'FLI reads, every hour, the comments on the Page\'s posts of the last '.config('fynnhub.meta.comment_days').' days and posts by others on or tagging the Page. A reply the Page posts counts as the response; an approved reply can be posted from FLI.')
            ->fillForm(fn (ReputationSource $record): array => ['meta_page_id' => $record->meta_page_id])
            ->schema([
                Select::make('meta_page_id')
                    ->label(fn (ReputationSource $record): string => $record->platform === ReputationPlatform::Instagram ? 'Instagram account' : 'Facebook Page')
                    ->options(fn (ReputationSource $record): array => MetaComments::pageOptions($record))
                    ->helperText('Pages of this client connected under Integrations → Meta connections.')
                    ->required(),
            ])
            ->action(function (ReputationSource $record, array $data): void {
                DomainRules::attempt(fn (): ReputationSource => app(MetaComments::class)->connect(
                    $record,
                    filled($data['meta_page_id'] ?? null) ? (int) $data['meta_page_id'] : null,
                ));

                Notification::make()->title('Reading comments from '.$record->platform->getLabel())->body('Recent comments are being read; then every hour.')->success()->send();
            });
    }

    public static function readMetaAction(): Action
    {
        return Action::make('readMeta')
            ->label('Read comments now')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->authorize('update')
            ->visible(fn (ReputationSource $record): bool => $record->importsMetaComments() && $record->is_active)
            ->action(function (ReputationSource $record): void {
                ImportMetaComments::dispatch($record->getKey());

                Notification::make()->title('Reading comments from '.$record->platform->getLabel())->body('New comments appear in a few minutes.')->success()->send();
            });
    }

    public static function disconnectMetaAction(): Action
    {
        return Action::make('disconnectMeta')
            ->label('Stop reading from Meta')
            ->icon(Heroicon::OutlinedXCircle)
            ->authorize('update')
            ->visible(fn (ReputationSource $record): bool => $record->importsMetaComments())
            ->requiresConfirmation()
            ->modalDescription('FLI stops reading the Page. Comments already read stay.')
            ->action(function (ReputationSource $record): void {
                app(MetaComments::class)->disconnect($record);

                Notification::make()->title('Comments are no longer read from Meta')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageReputationSources::route('/'),
        ];
    }
}
