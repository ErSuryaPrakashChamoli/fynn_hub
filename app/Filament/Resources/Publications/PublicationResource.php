<?php

namespace App\Filament\Resources\Publications;

use App\Enums\Feature;
use App\Enums\PublicationMode;
use App\Enums\PublicationStatus;
use App\Enums\SocialPlatform;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Filament\Resources\Publications\Actions\PublicationActions;
use App\Filament\Resources\Publications\Pages\ListPublications;
use App\Models\Publication;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The publishing queue: every scheduled post, what it is waiting for, and
 * what went wrong. Posts made by hand wait here for a person to confirm.
 */
class PublicationResource extends Resource
{
    protected static ?string $model = Publication::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Publishing';

    protected static ?string $modelLabel = 'post';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::SocialPublishing) && parent::canAccess();
    }

    /**
     * The organization's timezone, in which posts are scheduled and shown.
     */
    public static function timezone(): string
    {
        return TenantContext::organization()?->timezone ?? (string) config('app.timezone');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Publication::query()->whereIn('status', [PublicationStatus::AwaitingConfirmation, PublicationStatus::Failed])->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Waiting for a person';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['contentItem', 'socialAccount', 'workspace', 'latestInsight']))
            ->defaultSort('scheduled_for', 'desc')
            ->recordUrl(fn (Publication $record): string => ContentItemResource::getUrl('view', ['record' => $record->content_item_id]))
            ->columns(self::columns())
            ->filters([
                SelectFilter::make('status')->options(PublicationStatus::class)->multiple(),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('platform')
                    ->options(SocialPlatform::class)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('socialAccount', fn (Builder $accounts) => $accounts->where('platform', $data['value']))
                        : $query),
                SelectFilter::make('mode')->options(PublicationMode::class),
            ])
            ->recordActions([
                ActionGroup::make(PublicationActions::all()),
            ]);
    }

    /**
     * @return list<TextColumn>
     */
    public static function columns(bool $withContent = true): array
    {
        return array_values(array_filter([
            TextColumn::make('scheduled_for')->label('Post at')->dateTime('d M Y, H:i', self::timezone())->sortable(),
            $withContent ? TextColumn::make('contentItem.title')->label('Content')->wrap()->searchable() : null,
            $withContent ? TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace') : null,
            TextColumn::make('socialAccount.name')->label('Account')->description(fn (Publication $record): string => $record->socialAccount->platform->getLabel()),
            TextColumn::make('mode')->badge()->color('gray'),
            TextColumn::make('status')->badge()->description(fn (Publication $record): ?string => $record->last_error === null ? null : mb_strimwidth($record->last_error, 0, 120, '…')),
            TextColumn::make('content_version')->label('Version')->prefix('v'),
            TextColumn::make('latestInsight.reach')
                ->label('Reach')
                ->numeric()
                ->placeholder('—')
                ->description(fn (Publication $record): ?string => self::figuresSource($record)),
            TextColumn::make('engagement')
                ->label('Engagement')
                ->state(fn (Publication $record): ?int => $record->latestInsight?->engagements())
                ->numeric()
                ->placeholder('—')
                ->tooltip('Likes and reactions, comments, shares and saves'),
            TextColumn::make('external_url')
                ->label('Post')
                ->formatStateUsing(fn (): string => 'Open')
                ->url(fn (Publication $record): ?string => $record->external_url, shouldOpenInNewTab: true)
                ->placeholder('—'),
        ]));
    }

    /**
     * Where the newest figures of a post come from and their day, as
     * "Read from Instagram · 15 Dec".
     */
    public static function figuresSource(Publication $record): ?string
    {
        $insight = $record->latestInsight;

        return $insight === null ? null : ucfirst($insight->source->describe($record->socialAccount->platform)).' · '.$insight->as_of->format('j M');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPublications::route('/'),
        ];
    }
}
