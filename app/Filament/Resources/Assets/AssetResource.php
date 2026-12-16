<?php

namespace App\Filament\Resources\Assets;

use App\Enums\AssetRights;
use App\Enums\AssetType;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\Assets\RelationManagers\VersionsRelationManager;
use App\Filament\Resources\Assets\Schemas\AssetInfolist;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\Asset;
use App\Models\AssetCollection;
use App\Models\Brand;
use App\Models\User;
use App\Services\Content\AssetLibrary;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Every client's creative assets with tags, collections, usage rights and
 * file versions. Files are downloadable only after a clean malware scan.
 * Client users see the assets shared with them.
 */
class AssetResource extends Resource
{
    protected static ?string $model = Asset::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Asset library';

    protected static ?string $recordTitleAttribute = 'title';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::ContentStudio) && parent::canAccess();
    }

    /**
     * Client users see only usable assets shared with them.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('currentVersion.renditions');

        return Auth::user()?->hasPermission(Permission::ViewContent)
            ? $query
            : $query->where('shared_with_client', true)->usable();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('workspace_id')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->options(fn (): array => ClientRequestResource::workspaceOptions())
                            ->required()
                            ->live()
                            ->visibleOn('create'),
                        self::fileUpload('file')->visibleOn('create'),
                        TextInput::make('title')->required()->maxLength(200),
                        Select::make('brand_id')
                            ->label('Brand')
                            ->options(fn (Get $get, ?Asset $record): array => Brand::query()->where('workspace_id', $record?->workspace_id ?? $get('workspace_id'))->orderBy('name')->pluck('name', 'id')->all()),
                        TagsInput::make('tags')->placeholder('Add a tag'),
                        Select::make('collection_ids')
                            ->label('Collections')
                            ->multiple()
                            ->options(fn (Get $get, ?Asset $record): array => AssetCollection::query()->where('workspace_id', $record?->workspace_id ?? $get('workspace_id'))->orderBy('name')->pluck('name', 'id')->all()),
                        Textarea::make('description')->rows(2)->maxLength(2000)->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Usage rights')
                    ->schema([
                        Select::make('rights')->options(AssetRights::class)->default(AssetRights::Owned)->required(),
                        TextInput::make('rights_holder')->label('Rights holder')->maxLength(200),
                        TextInput::make('license_reference')->label('Licence / reference')->maxLength(200),
                        DatePicker::make('rights_expire_on')->label('Rights expire on')->helperText('Expired assets cannot be used in new content.'),
                        Toggle::make('shared_with_client')->label('Visible to the client in the portal'),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * The upload field: a private disk, the accepted extensions and size,
     * and the original file name kept for downloads.
     */
    public static function fileUpload(string $name): FileUpload
    {
        return FileUpload::make($name)
            ->label('File')
            ->disk(fn (): string => (string) config('fynnhub.assets.disk'))
            ->directory(fn (): string => config('fynnhub.assets.directory').'/'.TenantContext::id())
            ->visibility('private')
            ->maxSize(fn (): int => (int) config('fynnhub.assets.max_asset_kilobytes'))
            ->storeFileNamesIn('original_name')
            ->preventFilePathTampering()
            ->required()
            ->helperText(fn (): string => 'Images, video, audio, documents and design files up to '.round((int) config('fynnhub.assets.max_asset_kilobytes') / 1024).' MB. Every file is scanned for malware before anyone can use it.')
            ->columnSpanFull();
    }

    public static function infolist(Schema $schema): Schema
    {
        return AssetInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'versions' => fn ($query) => $query->latest('number')->limit(1)]))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                ImageColumn::make('preview')
                    ->label('')
                    ->state(fn (Asset $record): ?string => app(AssetLibrary::class)->previewUrl($record))
                    ->imageHeight(48),
                TextColumn::make('title')->searchable()->wrap()->description(fn (Asset $record): ?string => $record->currentVersion?->original_name),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->sortable(),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('tags')->badge()->color('gray')->toggleable(),
                TextColumn::make('scan')
                    ->label('File')
                    ->badge()
                    ->state(fn (Asset $record) => $record->versions->first()?->scan_status)
                    ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ViewContent) === true),
                TextColumn::make('rights_expire_on')
                    ->label('Rights until')
                    ->date('d M Y')
                    ->placeholder('No limit')
                    ->sortable()
                    ->color(fn (Asset $record): ?string => $record->rightsExpired() ? 'danger' : null),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('type')->options(AssetType::class)->multiple(),
                SelectFilter::make('collections')->relationship('collections', 'name')->multiple()->preload(),
                Filter::make('tag')
                    ->schema([TextInput::make('tag')->label('Tag')])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['tag'] ?? null) ? $query->whereJsonContains('tags', $data['tag']) : $query),
                Filter::make('rights_expiring')
                    ->label('Rights expiring within 30 days or expired')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('rights_expire_on')->whereDate('rights_expire_on', '<=', today()->addDays(30))),
                TernaryFilter::make('archived')
                    ->nullable()
                    ->attribute('archived_at')
                    ->default(false)
                    ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ViewContent) === true),
            ])
            ->recordActions([
                ViewAction::make(),
                self::downloadAction(),
            ]);
    }

    public static function downloadAction(): Action
    {
        return Action::make('download')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize('download')
            ->visible(fn (Asset $record): bool => $record->currentVersion?->isUsable() === true)
            ->action(function (Asset $record): StreamedResponse {
                $user = Auth::user();
                assert($user instanceof User);

                return app(AssetLibrary::class)->download($record, $user);
            });
    }

    public static function getRelations(): array
    {
        return [
            'versions' => VersionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAssets::route('/'),
            'create' => CreateAsset::route('/create'),
            'view' => ViewAsset::route('/{record}'),
            'edit' => EditAsset::route('/{record}/edit'),
        ];
    }
}
