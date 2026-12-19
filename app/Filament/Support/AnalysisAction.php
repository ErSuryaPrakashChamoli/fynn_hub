<?php

namespace App\Filament\Support;

use App\Enums\AnalysisKind;
use App\Filament\Resources\AnalysisNotes\AnalysisNoteResource;
use App\Models\AnalysisNote;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Analysis\AnalysisNotes;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * The button that asks the AI to analyse what a screen shows. The draft is
 * kept as a note, unchecked, and opened for the member to check. Whether
 * it is offered is looked up once, however many rows of a table show it.
 */
class AnalysisAction
{
    /**
     * @param  Closure  $figures  the AnalysisFigures to send, evaluated like any action closure
     * @param  string  $sent  what the AI is sent, in words, for the member to read first
     */
    public static function make(AnalysisKind $kind, Closure $figures, string $sent): Action
    {
        $isOffered = null;

        return Action::make('analyse')
            ->label('Analyse with AI')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('gray')
            ->visible(function () use ($kind, &$isOffered): bool {
                return $isOffered ??= Gate::allows('create', AnalysisNote::class) && app(AiAssistant::class)->isAvailableFor($kind->purpose());
            })
            ->modalDescription("The AI is sent {$sent}, with anything you add here. No lead, contact or employee is sent. Its answer is kept as a draft for you to check against the figures.")
            ->schema([
                Textarea::make('guidance')
                    ->label('Anything it should look at?')
                    ->placeholder('Optional: we doubled the budget on the 10th; look at the blog pages')
                    ->rows(3)
                    ->maxLength(500),
            ])
            ->modalSubmitActionLabel('Analyse')
            ->action(function (Action $action, array $data) use ($figures): void {
                $user = Auth::user();
                assert($user instanceof User);

                $note = DomainRules::attempt(fn (): AnalysisNote => app(AnalysisNotes::class)->draft($action->evaluate($figures), $user, $data['guidance'] ?? null), 'No analysis');

                $action->redirect(AnalysisNoteResource::getUrl('view', ['record' => $note]));
            });
    }
}
