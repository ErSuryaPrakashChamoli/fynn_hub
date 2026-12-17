<?php

namespace App\Filament\Resources\Workflows\Pages;

use App\Enums\WorkflowStatus;
use App\Filament\Resources\Workflows\WorkflowResource;
use App\Filament\Support\DomainRules;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Marketing\Workflows\WorkflowManager;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * @property Workflow $record
 */
class ViewWorkflow extends ViewRecord
{
    protected static string $resource = WorkflowResource::class;

    public function getSubheading(): ?string
    {
        if (! in_array($this->record->status, [WorkflowStatus::Draft, WorkflowStatus::Paused], true)) {
            return null;
        }

        $problems = app(WorkflowManager::class)->problems($this->record);

        return $problems === [] ? null : 'Cannot be switched on yet: '.implode(' ', $problems);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('activate')
                ->label(fn (): string => $this->record->status === WorkflowStatus::Paused ? 'Resume' : 'Switch on')
                ->icon(Heroicon::OutlinedPlay)
                ->color('success')
                ->authorize('run')
                ->visible(fn (): bool => in_array($this->record->status, [WorkflowStatus::Draft, WorkflowStatus::Paused], true))
                ->requiresConfirmation()
                ->modalDescription(fn (): string => $this->record->status === WorkflowStatus::Paused
                    ? 'New '.$this->record->trigger->subjectNoun().' start again, and those in progress carry on from where they waited.'
                    : ($this->record->trigger->isLeadEvent() ? 'From now on, matching leads start this workflow.' : 'From now on, this workflow starts for '.$this->record->trigger->subjectNoun().' as described.').' Its steps can no longer change; duplicate it to make a new version.')
                ->action(function (): void {
                    DomainRules::attempt(fn () => app(WorkflowManager::class)->activate($this->record, $this->user()));
                    Notification::make()->title('Workflow switched on')->success()->send();
                    $this->refreshFormData(['status', 'activated_at']);
                }),
            Action::make('pause')
                ->icon(Heroicon::OutlinedPause)
                ->color('warning')
                ->authorize('run')
                ->visible(fn (): bool => $this->record->status === WorkflowStatus::Active)
                ->requiresConfirmation()
                ->modalDescription('No new leads start, and leads in progress wait where they are until you resume.')
                ->action(function (): void {
                    DomainRules::attempt(fn () => app(WorkflowManager::class)->pause($this->record, $this->user()));
                    Notification::make()->title('Workflow paused')->success()->send();
                    $this->refreshFormData(['status']);
                }),
            Action::make('archive')
                ->icon(Heroicon::OutlinedArchiveBox)
                ->color('danger')
                ->authorize('run')
                ->visible(fn (): bool => in_array($this->record->status, [WorkflowStatus::Active, WorkflowStatus::Paused], true))
                ->requiresConfirmation()
                ->modalDescription('Stops the workflow for good. Leads in progress stop and messages waiting to go out are not sent. Their history is kept.')
                ->action(function (): void {
                    DomainRules::attempt(fn () => app(WorkflowManager::class)->archive($this->record, $this->user()));
                    Notification::make()->title('Workflow archived')->success()->send();
                    $this->refreshFormData(['status']);
                }),
            ReplicateAction::make()
                ->label('Duplicate')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->excludeAttributes(['status', 'activated_at'])
                ->modalDescription('Makes a draft copy to change, for example to replace this workflow with a new version.')
                ->beforeReplicaSaved(function (Workflow $replica): void {
                    $replica->name = $this->copyName($replica);
                    $replica->status = WorkflowStatus::Draft;
                    $replica->created_by_user_id = Filament::auth()->id();
                })
                ->successRedirectUrl(fn (Workflow $replica): string => WorkflowResource::getUrl('edit', ['record' => $replica])),
            EditAction::make(),
        ];
    }

    private function copyName(Workflow $replica): string
    {
        $base = Str::limit('Copy of '.$replica->name, 140, '');

        for ($number = 1; ; $number++) {
            $name = $number === 1 ? $base : "{$base} ({$number})";

            if (! Workflow::query()->where('workspace_id', $replica->workspace_id)->where('name', $name)->exists()) {
                return $name;
            }
        }
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
