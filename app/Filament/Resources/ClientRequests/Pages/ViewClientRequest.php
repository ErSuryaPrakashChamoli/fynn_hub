<?php

namespace App\Filament\Resources\ClientRequests\Pages;

use App\Enums\Permission;
use App\Enums\RequestStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Support\DomainRules;
use App\Filament\Support\TeamMembers;
use App\Models\ClientRequest;
use App\Models\User;
use App\Services\Clients\ClientRequestDesk;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * One request and its conversation. Clients reply, escalate and accept the
 * resolution; the agency also assigns, adds internal notes and changes the
 * status.
 *
 * @property ClientRequest $record
 */
class ViewClientRequest extends ViewRecord
{
    protected static string $resource = ClientRequestResource::class;

    public function getTitle(): string
    {
        return $this->record->reference().': '.$this->record->subject;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->replyAction(),
            $this->changeStatusAction(),
            $this->acceptResolutionAction(),
            ActionGroup::make([
                $this->assignAction(),
                $this->escalateAction(),
            ])->label('More')->icon(Heroicon::OutlinedEllipsisVertical)->button()->color('gray'),
        ];
    }

    protected function replyAction(): Action
    {
        return Action::make('reply')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->visible(fn (): bool => $this->record->status !== RequestStatus::Closed)
            ->authorize('participate')
            ->schema([
                Textarea::make('body')->label('Message')->required()->rows(5)->maxLength(10_000),
                Toggle::make('internal')
                    ->label('Internal note (the client does not see it)')
                    ->visible(fn (): bool => $this->desk()->isAgency($this->user())),
            ])
            ->action(function (array $data): void {
                DomainRules::attempt(fn () => $this->desk()->comment($this->record, $this->user(), $data['body'], (bool) ($data['internal'] ?? false)));
                $this->record->refresh();
                Notification::make()->title('Message added')->success()->send();
            });
    }

    protected function changeStatusAction(): Action
    {
        return Action::make('changeStatus')
            ->label('Change status')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->authorize('update')
            ->fillForm(fn (): array => ['status' => $this->record->status])
            ->schema([
                Select::make('status')->options(RequestStatus::class)->required(),
                Textarea::make('note')->label('Message to the client (optional)')->rows(3)->maxLength(5000),
            ])
            ->action(function (array $data): void {
                $status = $data['status'] instanceof RequestStatus ? $data['status'] : RequestStatus::from($data['status']);
                $this->desk()->changeStatus($this->record, $status, $this->user(), $data['note'] ?? null);
                $this->record->refresh();
                Notification::make()->title('Status: '.$status->getLabel())->success()->send();
            });
    }

    protected function assignAction(): Action
    {
        return Action::make('assign')
            ->icon(Heroicon::OutlinedUserPlus)
            ->authorize('update')
            ->fillForm(fn (): array => ['assigned_to_user_id' => $this->record->assigned_to_user_id])
            ->schema([
                Select::make('assigned_to_user_id')
                    ->label('Assign to')
                    ->options(fn (): array => TeamMembers::options(Permission::ManageRequests))
                    ->searchable(),
            ])
            ->action(function (array $data): void {
                $assignee = filled($data['assigned_to_user_id'] ?? null) ? User::query()->find($data['assigned_to_user_id']) : null;
                DomainRules::attempt(fn () => $this->desk()->assign($this->record, $assignee, $this->user()));
                $this->record->refresh();
                Notification::make()->title('Assignment saved')->success()->send();
            });
    }

    protected function escalateAction(): Action
    {
        return Action::make('escalate')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->color('danger')
            ->visible(fn (): bool => $this->record->status->isOpen())
            ->authorize('participate')
            ->modalDescription('Escalating makes the request urgent and alerts the agency\'s management.')
            ->schema([
                Textarea::make('reason')->label('Why does this need escalating?')->required()->rows(3)->maxLength(500),
            ])
            ->action(function (array $data): void {
                DomainRules::attempt(fn () => $this->desk()->escalate($this->record, $this->user(), $data['reason']));
                $this->record->refresh();
                Notification::make()->title('Request escalated')->warning()->send();
            });
    }

    protected function acceptResolutionAction(): Action
    {
        return Action::make('acceptResolution')
            ->label('Accept and close')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (): bool => $this->record->status === RequestStatus::Resolved && $this->desk()->isClient($this->user()))
            ->authorize('participate')
            ->requiresConfirmation()
            ->action(function (): void {
                DomainRules::attempt(fn () => $this->desk()->acceptResolution($this->record, $this->user()));
                $this->record->refresh();
                Notification::make()->title('Request closed')->success()->send();
            });
    }

    private function desk(): ClientRequestDesk
    {
        return app(ClientRequestDesk::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
