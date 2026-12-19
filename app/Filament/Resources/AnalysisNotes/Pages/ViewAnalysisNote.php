<?php

namespace App\Filament\Resources\AnalysisNotes\Pages;

use App\Filament\Resources\AnalysisNotes\AnalysisNoteResource;
use App\Filament\Support\DomainRules;
use App\Models\AnalysisNote;
use App\Models\User;
use App\Services\Analysis\AnalysisNotes;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * The note beside its figures: a member corrects it and saves it as
 * checked, or deletes it.
 *
 * @property AnalysisNote $record
 */
class ViewAnalysisNote extends ViewRecord
{
    protected static string $resource = AnalysisNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('check')
                ->label(fn (): string => $this->record->isChecked() ? 'Edit' : 'Check and save')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->authorize('update')
                ->modalWidth('3xl')
                ->modalDescription('Read it against the figures and correct it. Saving records you as the member who checked it.')
                ->fillForm(fn (): array => ['title' => $this->record->title, 'body' => $this->record->body])
                ->schema([
                    TextInput::make('title')->required()->maxLength(200),
                    Textarea::make('body')->label('Note')->rows(14)->required()->maxLength(10000),
                ])
                ->modalSubmitActionLabel('Save as checked')
                ->action(function (array $data): void {
                    DomainRules::attempt(fn () => app(AnalysisNotes::class)->check($this->record, (string) $data['title'], (string) $data['body'], $this->user()));
                    Notification::make()->title('Saved as checked')->success()->send();
                }),
            DeleteAction::make()
                ->modalDescription('The note and the figures kept with it are deleted. The request stays in the AI usage list.')
                ->using(function (): bool {
                    app(AnalysisNotes::class)->delete($this->record, $this->user());

                    return true;
                }),
        ];
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
