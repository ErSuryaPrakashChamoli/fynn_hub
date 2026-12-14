<?php

namespace App\Filament\Resources\Publications\Actions;

use App\Enums\PublicationStatus;
use App\Filament\Support\DomainRules;
use App\Models\Publication;
use App\Models\User;
use App\Services\Social\PublishingEngine;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * What the social team does with a post: confirm it went out (with its
 * link), record that it did not, cancel it before it is sent, or try a
 * failed one again.
 */
class PublicationActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [self::confirm(), self::markFailed(), self::cancel(), self::retry()];
    }

    public static function confirm(): Action
    {
        return Action::make('confirmPublished')
            ->label('Confirm posted')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->authorize('update')
            ->visible(fn (Publication $record): bool => in_array($record->status, [PublicationStatus::AwaitingConfirmation, PublicationStatus::Failed], true))
            ->modalDescription(fn (Publication $record): string => 'Post the text below on '.$record->socialAccount->name.', then paste the link to the post.')
            ->fillForm(fn (Publication $record): array => ['text' => $record->payload['text'] ?? ''])
            ->schema([
                Textarea::make('text')->label('Text to post')->rows(5)->disabled()->dehydrated(false),
                TextInput::make('url')->label('Link to the post')->url()->maxLength(500)->required(),
            ])
            ->action(fn (Publication $record, array $data) => self::run(fn () => self::engine()->confirm($record, self::user(), $data['url']), 'Marked as posted'));
    }

    public static function markFailed(): Action
    {
        return Action::make('markFailed')
            ->label('It was not posted')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->authorize('update')
            ->visible(fn (Publication $record): bool => $record->status === PublicationStatus::AwaitingConfirmation)
            ->schema([Textarea::make('reason')->label('Why?')->required()->rows(2)->maxLength(1000)])
            ->action(fn (Publication $record, array $data) => self::run(fn () => self::engine()->markFailed($record, self::user(), $data['reason']), 'Marked as not posted'));
    }

    public static function cancel(): Action
    {
        return Action::make('cancelPublication')
            ->label('Cancel')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (Publication $record): bool => $record->status === PublicationStatus::Scheduled)
            ->requiresConfirmation()
            ->action(fn (Publication $record) => self::run(fn () => self::engine()->cancel($record, self::user()), 'Cancelled'));
    }

    public static function retry(): Action
    {
        return Action::make('retryPublication')
            ->label('Try again now')
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize('update')
            ->visible(fn (Publication $record): bool => $record->status === PublicationStatus::Failed)
            ->requiresConfirmation()
            ->action(fn (Publication $record) => self::run(fn () => self::engine()->retry($record, self::user()), 'Queued again'));
    }

    private static function run(callable $operation, string $title): void
    {
        DomainRules::attempt($operation(...));
        Notification::make()->title($title)->success()->send();
    }

    private static function engine(): PublishingEngine
    {
        return app(PublishingEngine::class);
    }

    private static function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
