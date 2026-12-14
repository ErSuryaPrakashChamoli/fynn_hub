<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Enums\AssignmentStatus;
use App\Enums\DistributionStatus;
use App\Enums\ReviewStatus;
use App\Filament\Resources\Leads\Actions\LeadReviewActions;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Support\DomainRules;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Distribution\DistributionEngine;
use App\Services\Distribution\LeadDistributor;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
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
        $refresh = fn (): mixed => $this->refreshFormData(['distribution_status', 'distribution_reason', 'review_status', 'review_reason', 'customer_name', 'quality_score']);

        return [
            LeadReviewActions::approve($refresh),
            LeadReviewActions::reject($refresh),
            $this->revealContactAction(),
            $this->queueForLmsAction(),
            $this->requestAssignmentAction(),
            ActionGroup::make([
                LeadReviewActions::correct($refresh),
                LeadReviewActions::recordConsent($refresh),
            ])->label('More')->button()->color('gray'),
        ];
    }

    /**
     * Asks the LMS to assign the lead to a chosen employee (or by its own
     * rules). The LMS confirms or refuses; nothing is assigned in FLI alone.
     */
    protected function requestAssignmentAction(): Action
    {
        return Action::make('requestAssignment')
            ->label('Request assignment')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('update', $this->record)
                && in_array($this->record->distribution_status, [DistributionStatus::Delivered, DistributionStatus::DuplicateInLms], true)
                && ! in_array($this->record->assignment_status, [AssignmentStatus::Requested, AssignmentStatus::Claimed, AssignmentStatus::Pooled], true))
            ->modalHeading('Ask the LMS to assign this lead')
            ->modalDescription('The LMS confirms or refuses the request. A refusal marks the lead as needing attention again.')
            ->schema([
                Select::make('lms_employee_id')
                    ->label('Employee')
                    ->options(fn (): array => LmsEmployee::query()->orderBy('name')->pluck('name', 'lms_employee_id')->all())
                    ->searchable()
                    ->placeholder('Let the LMS choose'),
            ])
            ->action(function (array $data, DistributionEngine $engine): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                /** @var User $user */
                $user = Auth::user();
                $employeeId = blank($data['lms_employee_id'] ?? null) ? null : (string) $data['lms_employee_id'];
                $name = $employeeId === null ? null : LmsEmployee::query()->where('lms_employee_id', $employeeId)->value('name');

                DomainRules::attempt(fn () => $engine->requestManually($this->record, $employeeId, $name, $user));

                Notification::make()->title('Assignment requested')->body('Waiting for the LMS to confirm.')->success()->send();

                $this->refreshFormData(['assignment_status']);
            });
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
                && $this->record->review_status !== ReviewStatus::Pending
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
