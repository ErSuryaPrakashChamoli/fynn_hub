<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Enums\AssignmentStatus;
use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\ReviewStatus;
use App\Filament\Resources\Leads\Actions\LeadReviewActions;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Publications\PublicationResource;
use App\Filament\Support\DomainRules;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Distribution\DistributionEngine;
use App\Services\Distribution\LeadDistributor;
use App\Services\Leads\SalesOutcomeRecorder;
use App\Services\Privacy\PersonalDataRequests;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
            $this->recordProgressAction(),
            ActionGroup::make([
                LeadReviewActions::correct($refresh),
                LeadReviewActions::recordConsent($refresh),
                $this->exportPersonalDataAction(),
                $this->erasePersonalDataAction(),
            ])->label('More')->button()->color('gray'),
        ];
    }

    /**
     * Everything held about the person, across all their leads, as a file
     * to hand to them (a subject access request).
     */
    protected function exportPersonalDataAction(): Action
    {
        return Action::make('exportPersonalData')
            ->label('Export personal data')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->visible(fn (): bool => Gate::allows('handlePrivacyRequest', $this->record))
            ->requiresConfirmation()
            ->modalHeading('Export this person\'s personal data')
            ->modalDescription('Downloads everything FynnHub holds about this person, across all their leads, as a file to give them. The export is recorded in the audit log.')
            ->modalSubmitActionLabel('Export')
            ->action(function (PersonalDataRequests $requests): StreamedResponse {
                abort_unless(Gate::allows('handlePrivacyRequest', $this->record), 403);

                /** @var User $user */
                $user = Auth::user();
                $data = DomainRules::attempt(fn (): array => $requests->export($this->record->contact, $user));

                return response()->streamDownload(
                    function () use ($data): void {
                        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    },
                    'personal-data-'.$this->record->reference.'.json',
                    ['Content-Type' => 'application/json'],
                );
            });
    }

    /**
     * Erases the person's data at their request: the leads stay, without
     * anything that identifies them, and nothing more is sent for them.
     */
    protected function erasePersonalDataAction(): Action
    {
        return Action::make('erasePersonalData')
            ->label('Erase personal data')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (): bool => Gate::allows('handlePrivacyRequest', $this->record) && ! $this->record->isErased())
            ->modalHeading('Erase this person\'s personal data')
            ->modalDescription('Clears the name, mobile, email, form answers and every other detail that identifies the person, on all their leads, and cancels what is still waiting to be sent to them or to the LMS. The leads stay without personal data, so reports keep their counts. This cannot be undone.')
            ->schema([
                Textarea::make('reason')
                    ->label('Why')
                    ->helperText('For example "Asked by email on 12 Dec". Do not include the person\'s details.')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
                TextInput::make('confirmation')
                    ->label(fn (): string => 'Type '.$this->record->reference.' to confirm')
                    ->required()
                    ->in(fn (): array => [$this->record->reference])
                    ->validationMessages(['in' => 'Type the lead reference exactly.']),
            ])
            ->modalSubmitActionLabel('Erase')
            ->action(function (array $data, PersonalDataRequests $requests): void {
                abort_unless(Gate::allows('handlePrivacyRequest', $this->record), 403);

                /** @var User $user */
                $user = Auth::user();
                $summary = DomainRules::attempt(fn (): array => $requests->erase($this->record->contact, $user, (string) $data['reason']));

                Notification::make()
                    ->title('Personal data erased')
                    ->body('Erased on '.implode(', ', $summary['leads']).'. '.($summary['lms_records'] === []
                        ? 'Ask the website team to erase the enquiry too if they hold it.'
                        : 'Ask the LMS team to erase record '.implode(', ', $summary['lms_records']).', and the website team the enquiry if they hold it.'))
                    ->success()
                    ->persistent()
                    ->send();

                $this->redirect(LeadResource::getUrl('view', ['record' => $this->record]));
            });
    }

    /**
     * Sales progress for a lead no LMS holds (see SalesOutcomeRecorder):
     * the step reached, an outcome, and the approved or disbursed amount.
     */
    protected function recordProgressAction(): Action
    {
        return Action::make('recordProgress')
            ->label('Record progress')
            ->icon(Heroicon::OutlinedFlag)
            ->color('gray')
            ->visible(fn (SalesOutcomeRecorder $recorder): bool => Gate::allows('update', $this->record) && $recorder->canRecord($this->record))
            ->modalHeading('Record sales progress')
            ->modalDescription('No LMS holds this lead, so its progress is recorded here. It counts in the qualified-lead, quality and attribution reports.')
            ->schema(fn (SalesOutcomeRecorder $recorder): array => [
                Select::make('milestone')
                    ->label('Step reached')
                    ->options(collect($recorder->nextMilestones($this->record))->mapWithKeys(fn (LmsMilestone $milestone): array => [$milestone->value => $milestone->getLabel()])->all())
                    ->placeholder('No change')
                    ->live(),
                TextInput::make('amount')
                    ->label(fn (Get $get): string => $get('milestone') === LmsMilestone::Disbursed->value ? 'Disbursed amount' : 'Approved amount')
                    ->prefix(TenantContext::currency())
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(99_999_999_999)
                    ->visible(fn (Get $get): bool => in_array($get('milestone'), [LmsMilestone::Approved->value, LmsMilestone::Disbursed->value], true)),
                Select::make('outcome')
                    ->options(fn (): array => [
                        ...collect(SalesOutcomeRecorder::Outcomes)
                            ->reject(fn (LmsOutcome $outcome): bool => $outcome === $this->record->lms_outcome)
                            ->mapWithKeys(fn (LmsOutcome $outcome): array => [$outcome->value => $outcome->getLabel()])
                            ->all(),
                        ...($this->record->lms_outcome === null ? [] : [SalesOutcomeRecorder::Reopen => 'Reopen (clear the outcome)']),
                    ])
                    ->placeholder('No change'),
                DateTimePicker::make('occurred_at')
                    ->label('When')
                    ->timezone(PublicationResource::timezone())
                    ->seconds(false)
                    ->default(now())
                    ->maxDate(now()->addDay()),
                Textarea::make('note')->rows(2)->maxLength(1000),
            ])
            ->action(function (array $data, SalesOutcomeRecorder $recorder): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                /** @var User $user */
                $user = Auth::user();

                DomainRules::attempt(fn () => $recorder->record($this->record, $data, $user));

                Notification::make()->title('Progress recorded')->success()->send();

                $this->refreshFormData(['lms_milestone', 'lms_outcome', 'lms_status_label']);
            });
    }

    /**
     * Asks the LMS to assign the lead to a chosen employee (or by its own
     * rules), with the reason for overriding the policy. The LMS confirms or
     * refuses; nothing is assigned in FLI alone.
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
                    ->options(fn (): array => LmsEmployee::query()->where('lms_scope', $this->record->currentLmsScope())->orderBy('name')->pluck('name', 'lms_employee_id')->all())
                    ->searchable()
                    ->placeholder('Let the LMS choose'),
                Textarea::make('reason')
                    ->label('Reason')
                    ->helperText('Why this lead should not follow the distribution policy. Kept with the decision and in the audit log.')
                    ->required()
                    ->minLength(5)
                    ->maxLength(200),
            ])
            ->action(function (array $data, DistributionEngine $engine): void {
                abort_unless(Gate::allows('update', $this->record), 403);

                /** @var User $user */
                $user = Auth::user();
                $employeeId = blank($data['lms_employee_id'] ?? null) ? null : (string) $data['lms_employee_id'];
                $name = $employeeId === null ? null : LmsEmployee::query()->where('lms_scope', $this->record->currentLmsScope())->where('lms_employee_id', $employeeId)->value('name');

                DomainRules::attempt(fn () => $engine->requestManually($this->record, $employeeId, $name, $user, (string) $data['reason']));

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
