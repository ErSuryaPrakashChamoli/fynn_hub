<?php

namespace App\Filament\Resources\Projects\Pages;

use App\Enums\ProjectStatus;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Support\DomainRules;
use App\Models\Project;
use App\Models\User;
use App\Services\Delivery\Projects;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewProject extends ViewRecord
{
    protected static string $resource = ProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->statusAction('start', 'Start', ProjectStatus::Active, Heroicon::OutlinedPlay, 'primary', [ProjectStatus::Planned]),
            $this->statusAction('resume', 'Resume', ProjectStatus::Active, Heroicon::OutlinedPlay, 'primary', [ProjectStatus::OnHold]),
            $this->statusAction('complete', 'Complete', ProjectStatus::Completed, Heroicon::OutlinedCheckCircle, 'success', [ProjectStatus::Active]),
            ActionGroup::make([
                $this->statusAction('hold', 'Put on hold', ProjectStatus::OnHold, Heroicon::OutlinedPause, 'warning', [ProjectStatus::Active]),
                $this->statusAction('cancel', 'Cancel the project', ProjectStatus::Cancelled, Heroicon::OutlinedXCircle, 'danger', [ProjectStatus::Planned, ProjectStatus::Active, ProjectStatus::OnHold])
                    ->requiresConfirmation(),
                $this->statusAction('reopen', 'Reopen', ProjectStatus::Active, Heroicon::OutlinedArrowUturnLeft, 'gray', [ProjectStatus::Completed, ProjectStatus::Cancelled]),
            ]),
            EditAction::make(),
        ];
    }

    /**
     * @param  list<ProjectStatus>  $from
     */
    private function statusAction(string $name, string $label, ProjectStatus $to, Heroicon $icon, string $color, array $from): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->authorize('update')
            ->visible(fn (Project $record): bool => in_array($record->status, $from, true))
            ->action(function (Project $record) use ($to): void {
                /** @var User $actor */
                $actor = Filament::auth()->user();

                DomainRules::attempt(fn () => app(Projects::class)->changeStatus($record, $to, $actor));
            });
    }
}
