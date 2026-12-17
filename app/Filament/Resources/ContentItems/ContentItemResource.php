<?php

namespace App\Filament\Resources\ContentItems;

use App\Enums\ContentFormat;
use App\Enums\ContentPlatform;
use App\Enums\ContentStage;
use App\Enums\DeliverableStatus;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ContentItems\Actions\ContentActions;
use App\Filament\Resources\ContentItems\Pages\CreateContentItem;
use App\Filament\Resources\ContentItems\Pages\EditContentItem;
use App\Filament\Resources\ContentItems\Pages\ListContentItems;
use App\Filament\Resources\ContentItems\Pages\ViewContentItem;
use App\Filament\Resources\ContentItems\RelationManagers\PublicationsRelationManager;
use App\Filament\Resources\ContentItems\RelationManagers\ReviewsRelationManager;
use App\Filament\Resources\ContentItems\RelationManagers\TasksRelationManager;
use App\Filament\Resources\ContentItems\RelationManagers\VersionsRelationManager;
use App\Filament\Resources\ContentItems\Schemas\ContentItemInfolist;
use App\Filament\Support\TeamMembers;
use App\Models\Brand;
use App\Models\ContentItem;
use App\Models\Deliverable;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Content in production for every client: from idea and brief through
 * internal and client review to approval. Client users see their own
 * content once it is put in front of them.
 */
class ContentItemResource extends Resource
{
    protected static ?string $model = ContentItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Content';

    protected static ?string $modelLabel = 'content item';

    protected static ?string $recordTitleAttribute = 'title';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::ContentStudio) && parent::canAccess();
    }

    /**
     * Client users only reach content put in front of them.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return Auth::user()?->hasPermission(Permission::ViewContent) ? $query : $query->visibleToClient();
    }

    public static function getNavigationBadge(): ?string
    {
        $user = Auth::user();
        $stage = match (true) {
            $user?->hasPermission(Permission::UseClientPortal) === true => ContentStage::ClientReview,
            $user?->hasPermission(Permission::ApproveContent) === true => ContentStage::InternalReview,
            default => null,
        };

        $count = $stage === null ? 0 : static::getEloquentQuery()->where('stage', $stage)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Awaiting your review';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->live()
                    ->disabledOn('edit'),
                Select::make('brand_id')
                    ->label('Brand')
                    ->options(fn (Get $get): array => Brand::query()->where('workspace_id', $get('workspace_id'))->orderBy('name')->pluck('name', 'id')->all()),
                TextInput::make('title')->required()->maxLength(200),
                Select::make('format')->options(ContentFormat::class)->default(ContentFormat::Post)->required(),
                CheckboxList::make('platforms')->options(ContentPlatform::class)->columns(3)->columnSpanFull(),
                TextInput::make('objective')->maxLength(255)->placeholder('Awareness, leads for the home loan offer…')->columnSpanFull(),
                Textarea::make('brief')->rows(5)->maxLength(10000)->helperText('With a brief, the item starts as briefed; without, as an idea.')->columnSpanFull(),
                DatePicker::make('planned_publish_on')->label('Planned publication'),
                DatePicker::make('due_on')->label('Draft due'),
                Select::make('deliverable_id')
                    ->label('Counts towards deliverable')
                    ->options(fn (Get $get): array => Deliverable::query()
                        ->where('workspace_id', $get('workspace_id'))
                        ->whereIn('status', DeliverableStatus::outstanding())
                        ->orderBy('due_on')
                        ->pluck('title', 'id')
                        ->all())
                    ->searchable()
                    ->visible(fn (): bool => app(Entitlements::class)->allows(Feature::ServiceDelivery))
                    ->helperText('Approving the content delivers it.')
                    ->disabledOn('edit'),
                Select::make('assigned_to_user_id')->label('Produced by')->options(fn (): array => TeamMembers::options(Permission::ManageContent))->searchable()->visibleOn('create'),
                Select::make('reviewer_user_id')->label('Reviewed by')->options(fn (): array => TeamMembers::options(Permission::ApproveContent))->searchable()->visibleOn('create'),
                Toggle::make('requires_client_approval')->label('Needs the client\'s approval')->default(true),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ContentItemInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'assignee']))
            ->defaultSort('planned_publish_on')
            ->columns([
                TextColumn::make('title')->searchable()->wrap()->description(fn (ContentItem $record): string => $record->format->getLabel()),
                TextColumn::make('workspace.name')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->sortable(),
                TextColumn::make('stage')->badge(),
                TextColumn::make('platforms')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state): string => ContentPlatform::tryFrom($state)?->getLabel() ?? $state)
                    ->toggleable(),
                TextColumn::make('planned_publish_on')->label('Publication')->date('d M Y')->sortable()->placeholder('—'),
                TextColumn::make('due_on')
                    ->label('Draft due')
                    ->date('d M Y')
                    ->sortable()
                    ->placeholder('—')
                    ->color(fn (ContentItem $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('assignee.name')->label('Produced by')->placeholder('—')->toggleable(),
                TextColumn::make('current_version')->label('Version')->numeric()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('stage')
                    ->options(ContentStage::class)
                    ->multiple()
                    ->default(fn (): array => Auth::user()?->hasPermission(Permission::ViewContent)
                        ? array_map(fn (ContentStage $stage): string => $stage->value, ContentStage::active())
                        : []),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('format')->options(ContentFormat::class)->multiple(),
                SelectFilter::make('assigned_to_user_id')
                    ->label('Produced by')
                    ->options(fn (): array => TeamMembers::options(Permission::ManageContent))
                    ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ViewContent) === true),
                Filter::make('mine')
                    ->label('Mine to produce or review')
                    ->query(fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('assigned_to_user_id', Auth::id())->orWhere('reviewer_user_id', Auth::id())))
                    ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ViewContent) === true),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([
                ContentActions::scheduleSelected(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            'tasks' => TasksRelationManager::class,
            'versions' => VersionsRelationManager::class,
            'reviews' => ReviewsRelationManager::class,
            'publications' => PublicationsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContentItems::route('/'),
            'create' => CreateContentItem::route('/create'),
            'view' => ViewContentItem::route('/{record}'),
            'edit' => EditContentItem::route('/{record}/edit'),
        ];
    }
}
