<?php

namespace App\Filament\Resources\ListeningTerms;

use App\Enums\Feature;
use App\Enums\ListeningTermKind;
use App\Enums\Sentiment;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ListeningTerms\Pages\ManageListeningTerms;
use App\Filament\Resources\ReputationItems\ReputationItemResource;
use App\Filament\Support\DomainRules;
use App\Models\ListeningTerm;
use App\Models\User;
use App\Services\Platform\Entitlements;
use App\Services\Reputation\Listening;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The hashtags, handles and words tracked for each client, its own and its
 * competitors', with how often each was mentioned in the last 30 days.
 * Mentions come in from listening tools' exports imported into a client's
 * listening source, and from the listening provider once one is chosen.
 */
class ListeningTermResource extends Resource
{
    protected static ?string $model = ListeningTerm::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHashtag;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 18;

    protected static ?string $navigationLabel = 'Hashtags and competitors';

    protected static ?string $modelLabel = 'tracked term';

    public const int RecentDays = 30;

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Reputation) && parent::canAccess();
    }

    public static function table(Table $table): Table
    {
        $recent = fn (Builder $query): Builder => $query->where('published_at', '>=', now()->subDays(self::RecentDays));

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace')->withCount([
                'items as recent_count' => $recent,
                'items as recent_negative_count' => fn (Builder $query): Builder => $recent($query)->where('sentiment', Sentiment::Negative),
            ]))
            ->defaultSort('term')
            ->columns([
                TextColumn::make('term')->searchable()->description(fn (ListeningTerm $record): string => $record->kind->getLabel()),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('competitor')->label('Whose')->placeholder('The client\'s own')->searchable(),
                TextColumn::make('recent_count')->label('Mentions, '.self::RecentDays.' days')->numeric()->sortable(),
                TextColumn::make('recent_negative_count')->label('Negative')->numeric()->sortable()
                    ->color(fn (int $state): ?string => $state > 0 ? 'danger' : null),
                IconColumn::make('is_active')->label('Tracking')->boolean(),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                TernaryFilter::make('competitor')
                    ->label('Whose')
                    ->placeholder('All')
                    ->trueLabel('Competitors\'')
                    ->falseLabel('The client\'s own')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('competitor'),
                        false: fn (Builder $query): Builder => $query->whereNull('competitor'),
                    ),
                SelectFilter::make('kind')->options(ListeningTermKind::class),
                TernaryFilter::make('is_active')->label('Tracking'),
            ])
            ->recordActions([
                Action::make('mentions')
                    ->label('Mentions')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->url(fn (ListeningTerm $record): string => ReputationItemResource::getUrl('index', ['filters' => ['term' => ['value' => $record->getKey()]]])),
                Action::make('pause')
                    ->icon(Heroicon::OutlinedPause)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (ListeningTerm $record): bool => $record->is_active)
                    ->requiresConfirmation()
                    ->modalDescription('Its matches stay, but new mentions are not matched to it and the listening provider is not asked for it.')
                    ->action(function (ListeningTerm $record): void {
                        DomainRules::attempt(fn (): ListeningTerm => app(Listening::class)->pause($record, self::user()));
                        Notification::make()->title("Paused {$record->term}")->success()->send();
                    }),
                Action::make('resume')
                    ->icon(Heroicon::OutlinedPlay)
                    ->authorize('update')
                    ->visible(fn (ListeningTerm $record): bool => ! $record->is_active)
                    ->action(function (ListeningTerm $record): void {
                        $result = DomainRules::attempt(fn (): array => app(Listening::class)->resume($record, self::user()));
                        Notification::make()->title("Tracking {$record->term} again")->body(self::foundIn($result['matched']))->success()->send();
                    }),
                DeleteAction::make()->modalDescription('The reviews and mentions stay in the inbox; only their match to this term is removed.'),
            ])
            ->emptyStateHeading('No terms tracked yet')
            ->emptyStateDescription('Track a client\'s hashtags, handles and name, and its competitors\', then import a listening tool\'s export into the client\'s listening source.');
    }

    public static function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }

    /**
     * How many recorded reviews and mentions a term was just matched to.
     */
    public static function foundIn(int $matched): ?string
    {
        return match ($matched) {
            0 => null,
            1 => 'Found in 1 review or mention already recorded.',
            default => "Found in {$matched} reviews and mentions already recorded.",
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageListeningTerms::route('/'),
        ];
    }
}
