<?php

namespace App\Filament\Resources\Deliverables\Actions;

use App\Enums\DeliverableStatus;
use App\Enums\Permission;
use App\Filament\Support\DomainRules;
use App\Filament\Support\TeamMembers;
use App\Models\Deliverable;
use App\Models\User;
use App\Services\Delivery\DeliveryTracker;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * The deliverable workflow as panel actions, shared by the list and the
 * record page. Each action appears only when the move is allowed from the
 * current status and the member may make it.
 */
class DeliverableActions
{
    /**
     * @return list<Action>
     */
    public static function all(): array
    {
        return [
            self::assign(),
            self::start(),
            self::complete(),
            self::approve(),
            self::requestRevision(),
            self::publish(),
            self::cancel(),
            self::restore(),
        ];
    }

    public static function assign(): Action
    {
        return Action::make('assign')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (Deliverable $record): bool => $record->status->isOutstanding())
            ->fillForm(fn (Deliverable $record): array => ['assigned_to_user_id' => $record->assigned_to_user_id])
            ->schema([
                Select::make('assigned_to_user_id')
                    ->label('Assign to')
                    ->options(fn (): array => TeamMembers::options(Permission::ViewDelivery))
                    ->searchable(),
            ])
            ->action(function (Deliverable $record, array $data): void {
                $assignee = filled($data['assigned_to_user_id'] ?? null) ? User::query()->find($data['assigned_to_user_id']) : null;
                DomainRules::attempt(fn () => self::tracker()->assign($record, $assignee, self::user()));
                Notification::make()->title('Assignment saved')->success()->send();
            });
    }

    public static function start(): Action
    {
        return self::move('start', 'Start', Heroicon::OutlinedPlay, DeliverableStatus::InProgress, 'update')
            ->action(fn (Deliverable $record) => self::run(fn () => self::tracker()->start($record, self::user()), 'Work started'));
    }

    public static function complete(): Action
    {
        return self::move('complete', 'Send for approval', Heroicon::OutlinedPaperAirplane, DeliverableStatus::Completed, 'update')
            ->color('primary')
            ->requiresConfirmation()
            ->modalDescription('The client is told the work is ready for their approval.')
            ->action(fn (Deliverable $record) => self::run(fn () => self::tracker()->complete($record, self::user()), 'Sent for approval'));
    }

    public static function approve(): Action
    {
        return self::move('approve', 'Approve', Heroicon::OutlinedCheckCircle, DeliverableStatus::Approved, 'review')
            ->color('success')
            ->requiresConfirmation()
            ->action(fn (Deliverable $record) => self::run(fn () => self::tracker()->approve($record, self::user()), 'Approved'));
    }

    public static function requestRevision(): Action
    {
        return Action::make('requestRevision')
            ->label('Ask for changes')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->authorize('review')
            ->visible(fn (Deliverable $record): bool => in_array($record->status, [DeliverableStatus::Completed, DeliverableStatus::Approved], true))
            ->modalDescription(fn (Deliverable $record): ?string => $record->agreement?->revision_limit === null
                ? null
                : "Revisions so far: {$record->revision_count} of {$record->agreement->revision_limit} included.")
            ->schema([
                Textarea::make('feedback')->label('What should change?')->required()->rows(4)->maxLength(5000),
            ])
            ->action(function (Deliverable $record, array $data): void {
                $beyondLimit = DomainRules::attempt(fn (): bool => self::tracker()->requestRevision($record, self::user(), $data['feedback']));

                Notification::make()
                    ->title('Sent back for changes')
                    ->body($beyondLimit ? 'This goes beyond the revisions included in the agreement.' : null)
                    ->status($beyondLimit ? 'warning' : 'success')
                    ->send();
            });
    }

    public static function publish(): Action
    {
        return self::move('publish', 'Mark published', Heroicon::OutlinedGlobeAlt, DeliverableStatus::Published, 'update')
            ->color('success')
            ->schema([
                TextInput::make('url')->label('Where it was published (URL)')->url()->maxLength(500),
            ])
            ->action(fn (Deliverable $record, array $data) => self::run(fn () => self::tracker()->publish($record, self::user(), $data['url'] ?? null), 'Marked as published'));
    }

    public static function cancel(): Action
    {
        return self::move('cancel', 'Cancel', Heroicon::OutlinedNoSymbol, DeliverableStatus::Cancelled, 'update')
            ->color('danger')
            ->schema([
                Textarea::make('reason')->required()->rows(2)->maxLength(500),
            ])
            ->action(fn (Deliverable $record, array $data) => self::run(fn () => self::tracker()->cancel($record, self::user(), $data['reason']), 'Cancelled'));
    }

    public static function restore(): Action
    {
        return Action::make('restore')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (Deliverable $record): bool => $record->status === DeliverableStatus::Cancelled)
            ->requiresConfirmation()
            ->action(fn (Deliverable $record) => self::run(fn () => self::tracker()->restore($record, self::user()), 'Restored'));
    }

    /**
     * An action for a status move, visible only when the move is allowed.
     */
    private static function move(string $name, string $label, Heroicon $icon, DeliverableStatus $to, string $ability): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->authorize($ability)
            ->visible(fn (Deliverable $record): bool => $record->status->canMoveTo($to));
    }

    private static function run(callable $operation, string $title): void
    {
        DomainRules::attempt($operation(...));
        Notification::make()->title($title)->success()->send();
    }

    private static function tracker(): DeliveryTracker
    {
        return app(DeliveryTracker::class);
    }

    private static function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
