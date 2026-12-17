<?php

namespace App\Filament\Resources\ReputationItems;

use App\Enums\Feature;
use App\Enums\ReputationKind;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ReputationItems\Pages\CreateReputationItem;
use App\Filament\Resources\ReputationItems\Pages\ListReputationItems;
use App\Filament\Resources\ReputationItems\Pages\ViewReputationItem;
use App\Models\ListeningTerm;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Reviews and mentions of the clients the member sees, and the response to
 * each: who handles it, the reply drafted and approved, and when it was
 * posted, or why none is needed. Mentions found by listening show the
 * tracked terms they contain, and the competitor when they are about one.
 */
class ReputationItemResource extends Resource
{
    protected static ?string $model = ReputationItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 16;

    protected static ?string $navigationLabel = 'Reviews and mentions';

    protected static ?string $modelLabel = 'review or mention';

    protected static ?string $pluralModelLabel = 'reviews and mentions';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Reputation) && parent::canAccess();
    }

    public static function getNavigationBadge(): ?string
    {
        $overdue = ReputationItem::query()->overdue()->count();

        return $overdue > 0 ? (string) $overdue : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Responses overdue';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('reputation_source_id')
                    ->label('Source')
                    ->options(fn (): array => self::sourceOptions())
                    ->in(fn (): array => array_keys(self::sourceOptions()))
                    ->required(),
                Select::make('kind')->options(ReputationKind::class)->placeholder('As usual for the platform'),
                Select::make('rating')->options([5 => '★★★★★ 5', 4 => '★★★★ 4', 3 => '★★★ 3', 2 => '★★ 2', 1 => '★ 1'])->placeholder('No rating'),
                TextInput::make('author_name')->label('Author')->maxLength(150),
                DateTimePicker::make('published_at')->label('Published')->seconds(false)->timezone(fn (): string => TenantContext::timezone())->default(now()),
                TextInput::make('url')->label('Link')->url()->maxLength(500),
                TextInput::make('channel')->label('Posted on')->maxLength(100)->placeholder('e.g. Instagram, a news site')->helperText('Where it was found, when the source is a listening tool.'),
                TextInput::make('title')->maxLength(200)->columnSpanFull(),
                Textarea::make('body')->label('Text')->rows(5)->maxLength(10000)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('source.name')->label('Source')->helperText(fn (ReputationItem $record): string => $record->source->platform->getLabel().($record->channel === null ? '' : ", on {$record->channel}")),
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('rating')->formatStateUsing(fn (int $state): string => self::stars($state))->placeholder('No rating'),
                        TextEntry::make('published_at')->label('Published')->dateTime('d M Y, H:i', timezone: TenantContext::timezone()),
                        TextEntry::make('author_name')->label('Author')->placeholder('—'),
                        TextEntry::make('url')->label('Link')->url(fn (ReputationItem $record): ?string => $record->url, shouldOpenInNewTab: true)->limit(40)->placeholder('—'),
                        TextEntry::make('sentiment')->badge()->helperText(fn (ReputationItem $record): string => match ($record->sentiment_source) {
                            ReputationItem::SentimentFromRating => 'From the rating',
                            ReputationItem::SentimentFromWords => 'Estimated from the words',
                            default => 'Set by a member',
                        }),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('response_due_at')->label('Response due')->dateTime('d M Y, H:i', timezone: TenantContext::timezone())->placeholder('—')
                            ->color(fn (ReputationItem $record): ?string => $record->isOverdue() ? 'danger' : null)
                            ->visible(fn (ReputationItem $record): bool => $record->status->isOpen()),
                        TextEntry::make('assignee.name')->label('Handled by')->placeholder('No one yet'),
                        TextEntry::make('terms.term')->label('Tracked terms')->badge()->visible(fn (ReputationItem $record): bool => $record->terms->isNotEmpty()),
                        TextEntry::make('competitor')->label('About a competitor')->visible(fn (ReputationItem $record): bool => $record->competitor !== null),
                        TextEntry::make('title')->columnSpanFull()->placeholder('—')->visible(fn (ReputationItem $record): bool => filled($record->title)),
                        TextEntry::make('body')->label('Text')->columnSpanFull()->placeholder('—'),
                    ])
                    ->columns(4),
                Section::make('Response')
                    ->schema([
                        TextEntry::make('reply_draft')->label('Draft reply')->columnSpanFull()->placeholder('No reply drafted')
                            ->hint(fn (ReputationItem $record): ?string => $record->reply_draft_by_ai ? 'Suggested by AI, not edited yet' : null)
                            ->hintIcon(fn (ReputationItem $record): ?Heroicon => $record->reply_draft_by_ai ? Heroicon::OutlinedSparkles : null)
                            ->hintColor('warning'),
                        TextEntry::make('draftedBy.name')->label('Drafted by')->placeholder('—'),
                        TextEntry::make('approvedBy.name')->label('Approved by')->placeholder('—'),
                        TextEntry::make('approved_at')->label('Approved')->dateTime('d M Y, H:i', timezone: TenantContext::timezone())->placeholder('—'),
                        TextEntry::make('reply')->label('Reply as posted')->columnSpanFull()->placeholder('—')->visible(fn (ReputationItem $record): bool => $record->status === ReputationStatus::Responded),
                        TextEntry::make('responded_at')->label('Posted')->dateTime('d M Y, H:i', timezone: TenantContext::timezone())->placeholder('—')->visible(fn (ReputationItem $record): bool => $record->status === ReputationStatus::Responded),
                        TextEntry::make('respondedBy.name')->label('Posted by')->placeholder('—')->visible(fn (ReputationItem $record): bool => $record->status === ReputationStatus::Responded),
                        TextEntry::make('closed_reason')->label('No response needed because')->columnSpanFull()->visible(fn (ReputationItem $record): bool => $record->status === ReputationStatus::NotNeeded),
                    ])
                    ->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['source', 'workspace', 'assignee', 'terms']))
            ->defaultSort('published_at', 'desc')
            ->columns([
                TextColumn::make('published_at')->label('Published')->since(TenantContext::timezone())->sortable(),
                TextColumn::make('source.name')->label('Source')->description(fn (ReputationItem $record): string => $record->source->platform->getLabel().($record->channel === null ? '' : " ({$record->channel})").' · '.$record->workspace->name),
                TextColumn::make('rating')->formatStateUsing(fn (int $state): string => self::stars($state))->placeholder('—')->sortable(),
                TextColumn::make('body')->label('Text')->limit(80)->wrap()->searchable()->description(fn (ReputationItem $record): ?string => $record->author_name),
                TextColumn::make('terms.term')->label('Tracked terms')->badge()->placeholder('—')
                    ->description(fn (ReputationItem $record): ?string => $record->competitor === null ? null : "About {$record->competitor}"),
                TextColumn::make('sentiment')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('response_due_at')->label('Due')->since(TenantContext::timezone())->placeholder('—')->sortable()
                    ->state(fn (ReputationItem $record): mixed => $record->status->isOpen() ? $record->response_due_at : null)
                    ->color(fn (ReputationItem $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('assignee.name')->label('Handled by')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('reputation_source_id')->label('Source')->options(fn (): array => self::sourceOptions()),
                SelectFilter::make('status')->options(ReputationStatus::class)->multiple(),
                SelectFilter::make('sentiment')->options(Sentiment::class),
                SelectFilter::make('kind')->options(ReputationKind::class),
                SelectFilter::make('term')
                    ->label('Tracked term')
                    ->options(fn (): array => self::termOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('terms', fn (Builder $terms): Builder => $terms->whereKey((int) $data['value']))
                        : $query),
                TernaryFilter::make('competitor')
                    ->label('About')
                    ->placeholder('Anyone')
                    ->trueLabel('A competitor')
                    ->falseLabel('The client')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('competitor'),
                        false: fn (Builder $query): Builder => $query->whereNull('competitor'),
                    ),
                Filter::make('overdue')->label('Response overdue')->query(fn (Builder $query): Builder => $query->overdue()),
                Filter::make('mine')->label('Handled by me')->query(fn (Builder $query): Builder => $query->where('assigned_user_id', auth()->id())),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateHeading('No reviews or mentions yet')
            ->emptyStateDescription('Add a review source for a client, then import its export or add reviews by hand.');
    }

    /**
     * Active sources of the clients the member sees, labelled with the
     * client.
     *
     * @return array<int, string>
     */
    public static function sourceOptions(): array
    {
        return ReputationSource::query()
            ->where('is_active', true)
            ->with('workspace')
            ->get()
            ->sortBy(fn (ReputationSource $source): string => $source->workspace->name.' '.$source->name)
            ->mapWithKeys(fn (ReputationSource $source): array => [$source->getKey() => "{$source->workspace->name}: {$source->name} ({$source->platform->getLabel()})"])
            ->all();
    }

    /**
     * Tracked terms of the clients the member sees, labelled with the
     * client and, for a competitor's, the competitor.
     *
     * @return array<int, string>
     */
    public static function termOptions(): array
    {
        return ListeningTerm::query()
            ->with('workspace')
            ->get()
            ->sortBy(fn (ListeningTerm $term): string => $term->workspace->name.' '.$term->normalized)
            ->mapWithKeys(fn (ListeningTerm $term): array => [$term->getKey() => "{$term->workspace->name}: {$term->term}".($term->competitor === null ? '' : " ({$term->competitor})")])
            ->all();
    }

    public static function stars(int $rating): string
    {
        return str_repeat('★', $rating).str_repeat('☆', 5 - $rating);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReputationItems::route('/'),
            'create' => CreateReputationItem::route('/create'),
            'view' => ViewReputationItem::route('/{record}'),
        ];
    }
}
