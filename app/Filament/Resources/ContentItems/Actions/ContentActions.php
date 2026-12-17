<?php

namespace App\Filament\Resources\ContentItems\Actions;

use App\Enums\ContentStage;
use App\Enums\Feature;
use App\Enums\Permission;
use App\Enums\PublicationStatus;
use App\Enums\ReviewDecision;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Filament\Resources\ContentItems\Pages\ViewContentItem;
use App\Filament\Resources\Publications\PublicationResource;
use App\Filament\Support\DomainRules;
use App\Filament\Support\TeamMembers;
use App\Models\Asset;
use App\Models\ContentItem;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Content\ContentWorkflow;
use App\Services\Platform\Entitlements;
use App\Services\Social\PublicationScheduler;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The content workflow as panel actions. Each appears only in the stage
 * where it applies and for members allowed to take it.
 */
class ContentActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [
            self::assign(),
            self::startProduction(),
            self::suggestCopy(),
            self::submit(),
            self::approveInternally(),
            self::requestChangesInternally(),
            self::approveForClient(),
            self::requestChangesForClient(),
            self::schedule(),
            self::archive(),
            self::restore(),
        ];
    }

    public static function assign(): Action
    {
        return Action::make('assign')
            ->label('People')
            ->icon(Heroicon::OutlinedUserGroup)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (ContentItem $record): bool => $record->stage !== ContentStage::Archived)
            ->fillForm(fn (ContentItem $record): array => ['assigned_to_user_id' => $record->assigned_to_user_id, 'reviewer_user_id' => $record->reviewer_user_id])
            ->schema([
                Select::make('assigned_to_user_id')->label('Produced by')->options(fn (): array => TeamMembers::options(Permission::ManageContent))->searchable(),
                Select::make('reviewer_user_id')->label('Reviewed by')->options(fn (): array => TeamMembers::options(Permission::ApproveContent))->searchable()
                    ->helperText('Without a reviewer, the client\'s account manager reviews.'),
            ])
            ->action(function (ContentItem $record, array $data): void {
                DomainRules::attempt(fn () => self::workflow()->assign(
                    $record,
                    filled($data['assigned_to_user_id'] ?? null) ? (int) $data['assigned_to_user_id'] : null,
                    filled($data['reviewer_user_id'] ?? null) ? (int) $data['reviewer_user_id'] : null,
                    self::user(),
                ));
                Notification::make()->title('Saved')->success()->send();
            });
    }

    public static function startProduction(): Action
    {
        return Action::make('startProduction')
            ->label('Start production')
            ->icon(Heroicon::OutlinedPlay)
            ->authorize('update')
            ->visible(fn (ContentItem $record): bool => in_array($record->stage, [ContentStage::Idea, ContentStage::Briefed], true))
            ->action(fn (ContentItem $record) => self::run(fn () => self::workflow()->startProduction($record, self::user()), 'Production started'));
    }

    /**
     * Copy drafted by the AI, opened in the submission form to be edited.
     * Nothing is saved until the member submits it.
     */
    public static function suggestCopy(): Action
    {
        return Action::make('suggestCopy')
            ->label('Suggest copy')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (ContentItem $record): bool => $record->stage->canSubmit() && self::aiIsAvailable())
            ->schema([
                Textarea::make('guidance')
                    ->label('What should the copy say?')
                    ->placeholder('Optional: mention the festive offer, end with a call to apply')
                    ->rows(3)
                    ->maxLength(500),
            ])
            ->modalDescription('The AI is sent this item\'s format, platforms, title, objective and brief, the client\'s name, and when it came back for changes, the current draft and the reviewer\'s comment, with anything you add here. Nothing about leads or contacts is sent. You edit the suggestion before submitting it.')
            ->modalSubmitActionLabel('Suggest')
            ->action(function (ContentItem $record, array $data, ViewContentItem $livewire): void {
                $copy = DomainRules::attempt(fn (): string => self::workflow()->suggestCopy($record, self::user(), $data['guidance'] ?? null), 'No suggestion');
                $livewire->replaceMountedAction('submit', ['suggestion' => $copy]);
            });
    }

    public static function submit(): Action
    {
        return Action::make('submit')
            ->label('Submit for review')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('primary')
            ->authorize('update')
            ->visible(fn (ContentItem $record): bool => $record->stage->canSubmit())
            ->modalWidth('3xl')
            ->modalDescription(fn (array $arguments): string => (isset($arguments['suggestion']) ? 'Suggested by AI: read and edit it before submitting. ' : '').'Saved as a new version and sent to the reviewer.')
            ->fillForm(fn (ContentItem $record, array $arguments): array => [
                'body' => $arguments['suggestion'] ?? $record->body,
                'asset_ids' => $record->asset_ids ?? [],
                'notes' => isset($arguments['suggestion']) ? 'Started from copy suggested by AI.' : null,
            ])
            ->schema([
                Textarea::make('body')->label('Copy / caption')->rows(8)->maxLength(20000),
                Select::make('asset_ids')
                    ->label('Assets')
                    ->multiple()
                    ->searchable()
                    ->options(fn (ContentItem $record): array => Asset::query()
                        ->where('workspace_id', $record->workspace_id)
                        ->usable()
                        ->orderBy('title')
                        ->pluck('title', 'id')
                        ->all())
                    ->helperText('Only assets that passed the malware scan and whose rights have not expired.'),
                Textarea::make('notes')->label('What changed')->rows(2)->maxLength(1000),
            ])
            ->action(function (ContentItem $record, array $data): void {
                $version = DomainRules::attempt(fn () => self::workflow()->submit($record, self::user(), $data['body'] ?? null, $data['asset_ids'] ?? [], $data['notes'] ?? null));
                Notification::make()->title("Version {$version->number} submitted for review")->success()->send();
            });
    }

    public static function approveInternally(): Action
    {
        return Action::make('approveInternally')
            ->label(fn (ContentItem $record): string => $record->requires_client_approval ? 'Approve and send to client' : 'Approve')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->authorize('review')
            ->visible(fn (ContentItem $record): bool => $record->stage === ContentStage::InternalReview)
            ->schema([Textarea::make('comment')->rows(2)->maxLength(5000)])
            ->action(fn (ContentItem $record, array $data) => self::run(
                fn () => self::workflow()->reviewInternally($record, self::user(), ReviewDecision::Approved, $data['comment'] ?? null),
                $record->requires_client_approval ? 'Sent to the client' : 'Approved',
            ));
    }

    public static function requestChangesInternally(): Action
    {
        return Action::make('requestChangesInternally')
            ->label('Ask for changes')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->authorize('review')
            ->visible(fn (ContentItem $record): bool => $record->stage === ContentStage::InternalReview)
            ->schema([Textarea::make('comment')->label('What should change?')->required()->rows(4)->maxLength(5000)])
            ->action(fn (ContentItem $record, array $data) => self::run(
                fn () => self::workflow()->reviewInternally($record, self::user(), ReviewDecision::ChangesRequested, $data['comment']),
                'Sent back for changes',
            ));
    }

    public static function approveForClient(): Action
    {
        return Action::make('approveForClient')
            ->label('Approve')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->authorize('clientReview')
            ->visible(fn (ContentItem $record): bool => $record->stage === ContentStage::ClientReview)
            ->modalDescription(fn (): ?string => self::user()->hasPermission(Permission::UseClientPortal) ? null : 'Records the client\'s approval on their behalf.')
            ->schema([Textarea::make('comment')->rows(2)->maxLength(5000)])
            ->action(fn (ContentItem $record, array $data) => self::run(
                fn () => self::workflow()->reviewAsClient($record, self::user(), ReviewDecision::Approved, $data['comment'] ?? null),
                'Approved',
            ));
    }

    public static function requestChangesForClient(): Action
    {
        return Action::make('requestChangesForClient')
            ->label('Ask for changes')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->authorize('clientReview')
            ->visible(fn (ContentItem $record): bool => $record->stage === ContentStage::ClientReview)
            ->schema([Textarea::make('comment')->label('What should change?')->required()->rows(4)->maxLength(5000)])
            ->action(fn (ContentItem $record, array $data) => self::run(
                fn () => self::workflow()->reviewAsClient($record, self::user(), ReviewDecision::ChangesRequested, $data['comment']),
                'Sent back for changes',
            ));
    }

    /**
     * Schedules approved content to the client's social accounts, one post
     * per account, all or none.
     */
    public static function schedule(): Action
    {
        return Action::make('schedule')
            ->label('Schedule posts')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('primary')
            ->authorize('publish')
            ->visible(fn (ContentItem $record): bool => $record->stage === ContentStage::Approved && app(Entitlements::class)->allows(Feature::SocialPublishing))
            ->modalWidth('4xl')
            ->modalDescription(fn (): string => 'Times are in '.PublicationResource::timezone().'. Adapted copy is posted as written; it is not sent for approval again.')
            ->fillForm(fn (ContentItem $record): array => ['targets' => self::defaultTargets($record)])
            ->schema(fn (ContentItem $record): array => [
                Repeater::make('targets')
                    ->hiddenLabel()
                    ->schema([
                        Select::make('social_account_id')
                            ->label('Account')
                            ->options(fn (): array => self::accountOptions($record))
                            ->required()
                            ->distinct(),
                        DateTimePicker::make('scheduled_for')
                            ->label('Post at')
                            ->timezone(PublicationResource::timezone())
                            ->seconds(false)
                            ->required(),
                        TextInput::make('title')
                            ->label('Title')
                            ->placeholder('Empty: the content\'s title')
                            ->maxLength(200)
                            ->visible(fn (Get $get): bool => self::platformOf($get('social_account_id'))?->limits()['title_limit'] !== null)
                            ->columnSpanFull(),
                        Textarea::make('body')
                            ->label('Adapted copy')
                            ->placeholder('Empty: the approved copy')
                            ->rows(3)
                            ->maxLength(20000)
                            ->columnSpanFull(),
                        TagsInput::make('hashtags')
                            ->label('Hashtags')
                            ->placeholder('Add a hashtag')
                            ->helperText('Added on their own line at the end of the copy.')
                            ->columnSpanFull(),
                        Select::make('asset_ids')
                            ->label('Adapted assets')
                            ->placeholder('Empty: the approved assets')
                            ->multiple()
                            ->options(fn (): array => self::assetOptions($record)),
                        Select::make('cover_asset_id')
                            ->label('Cover image')
                            ->placeholder('The platform\'s choice')
                            ->options(fn (): array => self::assetOptions($record, imagesOnly: true))
                            ->visible(fn (Get $get): bool => self::platformOf($get('social_account_id'))?->limits()['supports_cover'] === true),
                        TextInput::make('link_url')->label('Link')->url()->maxLength(500),
                    ])
                    ->columns(2)
                    ->minItems(1)
                    ->maxItems(20)
                    ->addActionLabel('Add an account'),
            ])
            ->action(function (ContentItem $record, array $data): void {
                $count = DomainRules::attempt(fn (): int => DB::transaction(function () use ($record, $data): int {
                    foreach ($data['targets'] as $target) {
                        $account = SocialAccount::query()->where('workspace_id', $record->workspace_id)->whereKey($target['social_account_id'] ?? null)->first()
                            ?? throw ValidationException::withMessages(['social_account_id' => 'Choose an account of this client.']);

                        app(PublicationScheduler::class)->schedule($record, $account, Carbon::parse($target['scheduled_for']), $target, self::user());
                    }

                    return count($data['targets']);
                }));

                Notification::make()->title($count === 1 ? '1 post scheduled' : "{$count} posts scheduled")->success()->send();
            });
    }

    /**
     * Schedules several approved items of one client to the same accounts,
     * one after the other, with their approved copy; all or none.
     */
    public static function scheduleSelected(): BulkAction
    {
        return BulkAction::make('scheduleSelected')
            ->label('Schedule selected')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->visible(fn (): bool => Auth::user()?->hasPermission(Permission::ManageSocial) === true && app(Entitlements::class)->allows(Feature::SocialPublishing))
            ->modalDescription(fn (): string => 'Times are in '.PublicationResource::timezone().'. Each item goes out with its approved copy, in order of its planned date: the first at the time chosen, each next one after the gap.')
            ->schema([
                Select::make('social_account_ids')
                    ->label('Accounts')
                    ->helperText('Accounts of the client whose content is selected.')
                    ->multiple()
                    ->required()
                    ->options(fn (): array => self::clientAccountOptions()),
                DateTimePicker::make('first_at')
                    ->label('First post at')
                    ->timezone(PublicationResource::timezone())
                    ->seconds(false)
                    ->required(),
                TextInput::make('gap_hours')->label('Hours between posts')->numeric()->minValue(0)->maxValue(744)->default(24)->required(),
            ])
            ->action(function (Collection $records, array $data): void {
                $count = DomainRules::attempt(function () use ($records, $data): int {
                    if ($records->pluck('workspace_id')->unique()->count() !== 1) {
                        throw ValidationException::withMessages(['content' => 'Choose content of one client.']);
                    }

                    $ids = array_map(intval(...), (array) ($data['social_account_ids'] ?? []));
                    $accounts = SocialAccount::query()->where('workspace_id', $records->first()->workspace_id)->whereKey($ids)->orderBy('name')->get();

                    if ($ids === [] || $accounts->count() !== count(array_unique($ids))) {
                        throw ValidationException::withMessages(['social_account_ids' => 'Choose accounts of this client.']);
                    }

                    $items = $records->sortBy(fn (ContentItem $item): string => ($item->planned_publish_on?->format('Y-m-d') ?? '9999-12-31').sprintf('%012d', $item->getKey()))->values();

                    return app(PublicationScheduler::class)->scheduleMany($items, $accounts, Carbon::parse($data['first_at']), (int) round((float) $data['gap_hours'] * 60), self::user());
                });

                Notification::make()->title($count === 1 ? '1 post scheduled' : "{$count} posts scheduled")->success()->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function archive(): Action
    {
        return Action::make('archive')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (ContentItem $record): bool => $record->stage !== ContentStage::Archived)
            ->requiresConfirmation()
            ->action(fn (ContentItem $record) => self::run(fn () => self::workflow()->archive($record, self::user()), 'Archived'));
    }

    public static function restore(): Action
    {
        return Action::make('restore')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (ContentItem $record): bool => $record->stage === ContentStage::Archived)
            ->action(fn (ContentItem $record) => self::run(fn () => self::workflow()->restore($record, self::user()), 'Restored'));
    }

    /**
     * One row per active account of the client not yet holding this
     * version, at the planned day's 10:00 (or an hour from now).
     *
     * @return list<array<string, mixed>>
     */
    private static function defaultTargets(ContentItem $record): array
    {
        $timezone = PublicationResource::timezone();
        $planned = $record->planned_publish_on === null ? null : Carbon::parse($record->planned_publish_on->toDateString().' 10:00', $timezone);
        $at = ($planned !== null && $planned->isFuture() ? $planned : now()->addHour()->startOfHour())->utc()->format('Y-m-d H:i:s');
        $taken = $record->publications()->where('content_version', $record->current_version)->whereIn('status', PublicationStatus::live())->pluck('social_account_id')->all();

        $targets = SocialAccount::query()
            ->where('workspace_id', $record->workspace_id)
            ->where('status', SocialAccountStatus::Active)
            ->whereKeyNot($taken)
            ->orderBy('name')
            ->pluck('id')
            ->map(fn (int $id): array => ['social_account_id' => $id, 'scheduled_for' => $at])
            ->all();

        return $targets === [] ? [['scheduled_for' => $at]] : array_values($targets);
    }

    /**
     * @return array<int, string>
     */
    private static function accountOptions(ContentItem $record): array
    {
        return SocialAccount::query()
            ->where('workspace_id', $record->workspace_id)
            ->where('status', SocialAccountStatus::Active)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (SocialAccount $account): array => [$account->getKey() => "{$account->name} · {$account->platform->getLabel()} · {$account->publisher->getLabel()}"])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function assetOptions(ContentItem $record, bool $imagesOnly = false): array
    {
        return Asset::query()
            ->where('workspace_id', $record->workspace_id)
            ->usable()
            ->when($imagesOnly, fn ($query) => $query->whereHas('currentVersion', fn ($query) => $query->where('mime_type', 'like', 'image/%')))
            ->orderBy('title')
            ->pluck('title', 'id')
            ->all();
    }

    /**
     * Active accounts of the clients the member can see, with the client's name.
     *
     * @return array<int, string>
     */
    private static function clientAccountOptions(): array
    {
        return SocialAccount::query()
            ->with('workspace')
            ->where('status', SocialAccountStatus::Active)
            ->orderBy('workspace_id')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (SocialAccount $account): array => [$account->getKey() => "{$account->workspace?->name} · {$account->name} · {$account->platform->getLabel()}"])
            ->all();
    }

    private static function platformOf(mixed $accountId): ?SocialPlatform
    {
        return filled($accountId) ? SocialAccount::query()->whereKey($accountId)->value('platform') : null;
    }

    private static function run(callable $operation, string $title): void
    {
        DomainRules::attempt($operation(...));
        Notification::make()->title($title)->success()->send();
    }

    private static function aiIsAvailable(): bool
    {
        $organization = TenantContext::organization();

        return $organization !== null && app(AiAssistant::class)->isAvailableTo($organization);
    }

    private static function workflow(): ContentWorkflow
    {
        return app(ContentWorkflow::class);
    }

    private static function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
