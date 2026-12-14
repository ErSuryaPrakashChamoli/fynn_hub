<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Resources\Leads\LeadResource;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Distribution\LeadDistributor;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * @property Lead $record
 */
class ViewLead extends ViewRecord
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->revealContactAction(),
            $this->queueForLmsAction(),
        ];
    }

    /**
     * Contact details are masked everywhere else. Each reveal is recorded in
     * the audit log with the reason given.
     */
    protected function revealContactAction(): Action
    {
        return Action::make('revealContact')
            ->label('Reveal contact details')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('revealContact', $this->record))
            ->modalHeading('Reveal contact details')
            ->modalDescription('The reveal and your reason are recorded in the audit log.')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->required()
                    ->minLength(5)
                    ->maxLength(250),
            ])
            ->modalSubmitActionLabel('Reveal')
            ->action(function (array $data): void {
                abort_unless(Gate::allows('revealContact', $this->record), 403);

                app(AuditLogger::class)->log(
                    'lead.contact_revealed',
                    "Contact details of lead {$this->record->reference} revealed",
                    $this->record,
                    ['reason' => $data['reason']],
                );

                $this->replaceMountedAction('contactDetails');
            });
    }

    /**
     * Opened only by the reveal action above, after the audit entry exists.
     */
    public function contactDetailsAction(): Action
    {
        return Action::make('contactDetails')
            ->modalHeading('Contact details')
            ->authorize(fn (): bool => Gate::allows('revealContact', $this->record) && $this->hasJustRevealed())
            ->schema([
                TextEntry::make('mobile')
                    ->state(fn (): ?string => $this->record->contact?->mobile)
                    ->placeholder('Not provided')
                    ->copyable(),
                TextEntry::make('email')
                    ->state(fn (): ?string => $this->record->contact?->email)
                    ->placeholder('Not provided')
                    ->copyable(),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    protected function queueForLmsAction(): Action
    {
        return Action::make('queueForLms')
            ->label('Send to LMS')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->visible(fn (LeadDistributor $distributor): bool => Gate::allows('update', $this->record)
                && $distributor->canQueueManually($this->record))
            ->modalHeading('Send this lead to the LMS')
            ->modalDescription('This overrides the distribution rule that held the lead back. The lead is created in FYNN-ON once delivery succeeds.')
            ->schema([
                Textarea::make('note')
                    ->label('Why should this lead go to the LMS?')
                    ->required()
                    ->minLength(5)
                    ->maxLength(250),
            ])
            ->action(function (array $data, LeadDistributor $distributor): void {
                abort_unless(Gate::allows('update', $this->record) && $distributor->canQueueManually($this->record), 403);

                /** @var User $user */
                $user = Auth::user();
                $distributor->queueManually($this->record, $user, $data['note']);

                Notification::make()->title('Lead queued for the LMS')->success()->send();

                $this->refreshFormData(['distribution_status']);
            });
    }

    private function hasJustRevealed(): bool
    {
        return AuditLog::query()
            ->whereMorphedTo('subject', $this->record)
            ->where('action', 'lead.contact_revealed')
            ->where('user_id', Auth::id())
            ->where('created_at', '>=', now()->subMinutes(2))
            ->exists();
    }
}
