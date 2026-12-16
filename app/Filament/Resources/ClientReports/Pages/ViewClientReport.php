<?php

namespace App\Filament\Resources\ClientReports\Pages;

use App\Filament\Resources\ClientReports\ClientReportResource;
use App\Filament\Support\DomainRules;
use App\Models\ClientReport;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Clients\ClientReports;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * @property ClientReport $record
 */
class ViewClientReport extends ViewRecord
{
    protected static string $resource = ClientReportResource::class;

    public function getTitle(): string
    {
        return "{$this->record->workspace?->name}: {$this->record->month->format('F Y')}";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('suggestSummary')
                ->label('Suggest summary')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => ! $this->record->isPublished() && $this->aiIsAvailable())
                ->schema([
                    Textarea::make('guidance')
                        ->label('Anything the summary should cover?')
                        ->placeholder('Optional: the festive campaign started on the 20th; propose a budget review')
                        ->rows(3)
                        ->maxLength(500),
                ])
                ->modalDescription('The AI is sent the month, the client\'s name and this report\'s figures, with anything you add here. No lead or contact is sent. You read and edit the suggestion before saving it.')
                ->modalSubmitActionLabel('Suggest')
                ->action(function (array $data): void {
                    $summary = DomainRules::attempt(fn (): string => $this->reports()->suggestSummary($this->record, $this->user(), $data['guidance'] ?? null), 'No suggestion');
                    $this->replaceMountedAction('writeSummary', ['suggestion' => $summary]);
                }),
            Action::make('writeSummary')
                ->label(fn (): string => blank($this->record->summary) ? 'Write summary' : 'Edit summary')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => ! $this->record->isPublished())
                ->modalWidth('3xl')
                ->modalDescription(fn (array $arguments): string => isset($arguments['suggestion'])
                    ? 'Suggested by AI from the figures below: check every statement against them and edit before saving.'
                    : 'What the client reads above the figures.')
                ->fillForm(fn (array $arguments): array => ['summary' => $arguments['suggestion'] ?? $this->record->summary])
                ->schema([
                    Textarea::make('summary')->hiddenLabel()->rows(12)->required()->maxLength(5000),
                ])
                ->action(function (array $data): void {
                    DomainRules::attempt(fn () => $this->reports()->saveSummary($this->record, (string) $data['summary'], $this->user()));
                    Notification::make()->title('Summary saved')->success()->send();
                }),
            Action::make('refreshFigures')
                ->label('Refresh figures')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => ! $this->record->isPublished())
                ->requiresConfirmation()
                ->modalDescription('The figures are taken from the records again. Check that the summary still matches them.')
                ->action(function (): void {
                    DomainRules::attempt(fn () => $this->reports()->refreshFigures($this->record, $this->user()));
                    Notification::make()->title('Figures refreshed')->success()->send();
                }),
            Action::make('publish')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->authorize('update')
                ->visible(fn (): bool => ! $this->record->isPublished())
                ->requiresConfirmation()
                ->modalDescription('The client\'s users can then read the report, summary and figures, in their portal.')
                ->action(function (): void {
                    DomainRules::attempt(fn () => $this->reports()->publish($this->record, $this->user()), 'Not published');
                    Notification::make()->title('Published')->success()->send();
                }),
            Action::make('withdraw')
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => $this->record->isPublished())
                ->requiresConfirmation()
                ->modalDescription('The client\'s users no longer see the report until it is published again.')
                ->action(function (): void {
                    DomainRules::attempt(fn () => $this->reports()->withdraw($this->record, $this->user()));
                    Notification::make()->title('Withdrawn')->success()->send();
                }),
        ];
    }

    private function aiIsAvailable(): bool
    {
        $organization = TenantContext::organization();

        return $organization !== null && app(AiAssistant::class)->isAvailableTo($organization);
    }

    private function reports(): ClientReports
    {
        return app(ClientReports::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
