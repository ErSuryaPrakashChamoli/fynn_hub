<?php

namespace App\Filament\Resources\ContentItems\Actions;

use App\Enums\ContentStage;
use App\Enums\Permission;
use App\Enums\ReviewDecision;
use App\Filament\Support\DomainRules;
use App\Filament\Support\TeamMembers;
use App\Models\Asset;
use App\Models\ContentItem;
use App\Models\User;
use App\Services\Content\ContentWorkflow;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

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
            self::submit(),
            self::approveInternally(),
            self::requestChangesInternally(),
            self::approveForClient(),
            self::requestChangesForClient(),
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

    public static function submit(): Action
    {
        return Action::make('submit')
            ->label('Submit for review')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('primary')
            ->authorize('update')
            ->visible(fn (ContentItem $record): bool => $record->stage->canSubmit())
            ->modalWidth('3xl')
            ->modalDescription('Saved as a new version and sent to the reviewer.')
            ->fillForm(fn (ContentItem $record): array => ['body' => $record->body, 'asset_ids' => $record->asset_ids ?? []])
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

    private static function run(callable $operation, string $title): void
    {
        DomainRules::attempt($operation(...));
        Notification::make()->title($title)->success()->send();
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
