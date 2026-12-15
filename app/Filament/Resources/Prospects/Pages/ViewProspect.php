<?php

namespace App\Filament\Resources\Prospects\Pages;

use App\Enums\Permission;
use App\Enums\ProspectLostReason;
use App\Enums\ProspectStage;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Filament\Resources\Prospects\ProspectResource;
use App\Filament\Resources\Workspaces\WorkspaceResource;
use App\Filament\Support\DomainRules;
use App\Filament\Support\TeamMembers;
use App\Models\Prospect;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ProspectPipeline;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * @property Prospect $record
 */
class ViewProspect extends ViewRecord
{
    protected static string $resource = ProspectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->moveStageAction(),
            $this->winAction(),
            $this->loseAction(),
            $this->reopenAction(),
            Action::make('newProposal')
                ->label('New proposal')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->visible(fn (): bool => $this->record->stage->isOpen() && ProposalResource::canCreate())
                ->url(fn (): string => ProposalResource::getUrl('create', ['prospect' => $this->record->getKey()])),
            EditAction::make()->visible(fn (): bool => $this->record->stage->isOpen()),
        ];
    }

    protected function moveStageAction(): Action
    {
        return Action::make('moveStage')
            ->label('Move stage')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->visible(fn (): bool => $this->record->stage->isOpen())
            ->authorize('update')
            ->fillForm(fn (): array => ['stage' => $this->record->stage])
            ->schema([
                Select::make('stage')
                    ->options(collect(ProspectStage::open())->mapWithKeys(fn (ProspectStage $stage): array => [$stage->value => $stage->getLabel()])->all())
                    ->required(),
            ])
            ->action(function (array $data): void {
                $stage = $data['stage'] instanceof ProspectStage ? $data['stage'] : ProspectStage::from($data['stage']);
                DomainRules::attempt(fn (): Prospect => app(ProspectPipeline::class)->moveTo($this->record, $stage, $this->user()));
                $this->record->refresh();
                Notification::make()->title('Moved to '.$stage->getLabel())->success()->send();
            });
    }

    /**
     * Sign the prospect as a client: creates the client workspace with the
     * prospect's contact, documents and history, and its onboarding list.
     */
    protected function winAction(): Action
    {
        return Action::make('win')
            ->label('Won — add as client')
            ->icon(Heroicon::OutlinedTrophy)
            ->color('success')
            ->visible(fn (): bool => $this->record->stage->isOpen())
            ->authorize('update')
            ->modalDescription('Creates the client with this contact as its primary contact, moves the documents and communications across and starts the onboarding checklist.')
            ->fillForm(fn (): array => [
                'name' => $this->record->company_name,
                'account_manager_user_id' => $this->record->owner_user_id,
            ])
            ->schema([
                TextInput::make('name')->label('Client name')->required()->maxLength(255),
                TextInput::make('legal_name')->label('Legal name')->maxLength(255),
                Select::make('account_manager_user_id')
                    ->label('Account manager')
                    ->options(fn (): array => TeamMembers::options(Permission::ManageClients))
                    ->searchable(),
            ])
            ->action(function (array $data): void {
                $workspace = DomainRules::attempt(fn (): Workspace => app(ProspectPipeline::class)->win($this->record, $this->user(), $data));
                Notification::make()->title("{$workspace->name} is now a client")->success()->send();
                $this->redirect(WorkspaceResource::getUrl('view', ['record' => $workspace]));
            });
    }

    protected function loseAction(): Action
    {
        return Action::make('lose')
            ->label('Lost')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (): bool => $this->record->stage->isOpen())
            ->authorize('update')
            ->schema([
                Select::make('reason')->options(ProspectLostReason::class)->required(),
                Textarea::make('note')->rows(2)->maxLength(500),
            ])
            ->action(function (array $data): void {
                $reason = $data['reason'] instanceof ProspectLostReason ? $data['reason'] : ProspectLostReason::from($data['reason']);
                DomainRules::attempt(fn () => app(ProspectPipeline::class)->lose($this->record, $this->user(), $reason, $data['note'] ?? null));
                $this->record->refresh();
                Notification::make()->title('Marked as lost')->success()->send();
            });
    }

    protected function reopenAction(): Action
    {
        return Action::make('reopen')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (): bool => $this->record->stage === ProspectStage::Lost)
            ->authorize('update')
            ->requiresConfirmation()
            ->action(function (): void {
                DomainRules::attempt(fn () => app(ProspectPipeline::class)->reopen($this->record, $this->user()));
                $this->record->refresh();
                Notification::make()->title('Back in the pipeline')->success()->send();
            });
    }

    private function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
