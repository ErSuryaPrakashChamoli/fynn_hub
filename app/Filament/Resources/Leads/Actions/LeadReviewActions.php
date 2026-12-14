<?php

namespace App\Filament\Resources\Leads\Actions;

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
use App\Enums\RejectionReason;
use App\Enums\ReviewReason;
use App\Enums\ReviewStatus;
use App\Filament\Support\DomainRules;
use App\Models\Lead;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Leads\LeadCorrector;
use App\Services\Leads\LeadQualityScorer;
use App\Services\Leads\LeadReviewer;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Review queue and consent actions, shared by the lead page and the review
 * queue. Every decision goes through LeadReviewer, LeadCorrector or
 * ConsentLedger, which validate it and write the audit trail.
 */
class LeadReviewActions
{
    /**
     * @param  (Closure(Lead): void)|null  $after  refreshes the calling page
     */
    public static function approve(?Closure $after = null): Action
    {
        return Action::make('approveReview')
            ->label('Approve')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Lead $record): bool => self::canReview($record))
            ->modalHeading('Approve this lead')
            ->modalDescription(fn (Lead $record): string => $record->review_reason === ReviewReason::NoConsent
                ? 'The customer refused or withdrew consent to be contacted. Approve only if they have since asked to be contacted, and say so below.'
                : 'The lead goes to the LMS if its source sends leads there.')
            ->schema([
                Textarea::make('note')
                    ->label('Note')
                    ->maxLength(500)
                    ->required(fn (Lead $record): bool => $record->review_reason === ReviewReason::NoConsent),
            ])
            ->action(function (Lead $record, array $data) use ($after): void {
                abort_unless(self::canReview($record), 403);

                DomainRules::attempt(fn () => app(LeadReviewer::class)->approve($record, self::user(), $data['note'] ?? null));

                Notification::make()->title('Lead approved')->success()->send();

                if ($after !== null) {
                    $after($record);
                }
            });
    }

    /**
     * @param  (Closure(Lead): void)|null  $after
     */
    public static function reject(?Closure $after = null): Action
    {
        return Action::make('rejectReview')
            ->label('Reject')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Lead $record): bool => self::canReview($record))
            ->modalHeading('Reject this lead')
            ->modalDescription('The lead stays in FynnHub and is not sent to the LMS. Rejections count towards the source\'s junk rate.')
            ->schema(self::rejectionFields())
            ->action(function (Lead $record, array $data) use ($after): void {
                abort_unless(self::canReview($record), 403);

                DomainRules::attempt(fn () => app(LeadReviewer::class)->reject($record, self::user(), self::option(RejectionReason::class, $data['reason']), $data['note'] ?? null));

                Notification::make()->title('Lead rejected')->success()->send();

                if ($after !== null) {
                    $after($record);
                }
            });
    }

    /**
     * @param  (Closure(Lead): void)|null  $after
     */
    public static function correct(?Closure $after = null): Action
    {
        return Action::make('correctDetails')
            ->label('Correct details')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn (Lead $record): bool => Gate::allows('review', $record) && app(LeadCorrector::class)->canCorrect($record))
            ->modalHeading('Correct the customer\'s details')
            ->modalDescription('Fill in only what is wrong or missing. A corrected mobile links the lead to the person it belongs to. The change is audited.')
            ->schema([
                TextInput::make('customer_name')->label('Name')->maxLength(150),
                TextInput::make('mobile')->label('Mobile')->tel()->maxLength(20),
                TextInput::make('email')->label('Email')->email()->maxLength(191),
            ])
            ->action(function (Lead $record, array $data) use ($after): void {
                abort_unless(Gate::allows('review', $record), 403);

                DomainRules::attempt(fn () => app(LeadCorrector::class)->correct($record, $data, self::user()));

                Notification::make()->title('Details corrected')->body('Approve the lead to send it to the LMS.')->success()->send();

                if ($after !== null) {
                    $after($record);
                }
            });
    }

    /**
     * Record what the customer said about being contacted, for example a
     * request to stop calls.
     *
     * @param  (Closure(Lead): void)|null  $after
     */
    public static function recordConsent(?Closure $after = null): Action
    {
        return Action::make('recordConsent')
            ->label('Record consent')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('gray')
            ->visible(fn (Lead $record): bool => Gate::allows('update', $record))
            ->modalHeading('Record the customer\'s consent')
            ->modalDescription('Adds an entry to the customer\'s consent history; earlier entries are kept.')
            ->schema([
                Select::make('purpose')->options(ConsentPurpose::class)->default(ConsentPurpose::LeadContact->value)->required(),
                Select::make('channel')->options(ConsentChannel::class)->default(ConsentChannel::Any->value)->required(),
                Select::make('status')->label('Answer')->options(ConsentStatus::class)->required(),
                Textarea::make('note')->label('How did the customer say this?')->required()->minLength(5)->maxLength(500),
            ])
            ->action(function (Lead $record, array $data) use ($after): void {
                abort_unless(Gate::allows('update', $record), 403);

                app(ConsentLedger::class)->recordByOperator(
                    $record,
                    self::option(ConsentPurpose::class, $data['purpose']),
                    self::option(ConsentChannel::class, $data['channel']),
                    self::option(ConsentStatus::class, $data['status']),
                    $data['note'],
                    self::user(),
                );

                app(LeadQualityScorer::class)->apply($record);
                $record->save();

                Notification::make()->title('Consent recorded')->success()->send();

                if ($after !== null) {
                    $after($record);
                }
            });
    }

    public static function bulkApprove(): BulkAction
    {
        return BulkAction::make('approveSelected')
            ->label('Approve selected')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('Leads whose customer refused consent, or that still have missing details, are skipped: review them one by one.')
            ->action(fn (Collection $records) => self::eachReviewed($records, 'approved', fn (Lead $lead) => app(LeadReviewer::class)->approve($lead, self::user())))
            ->deselectRecordsAfterCompletion();
    }

    public static function bulkReject(): BulkAction
    {
        return BulkAction::make('rejectSelected')
            ->label('Reject selected')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->schema(self::rejectionFields())
            ->action(fn (Collection $records, array $data) => self::eachReviewed($records, 'rejected', fn (Lead $lead) => app(LeadReviewer::class)->reject($lead, self::user(), self::option(RejectionReason::class, $data['reason']), $data['note'] ?? null)))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * @return list<Select|Textarea>
     */
    private static function rejectionFields(): array
    {
        return [
            Select::make('reason')->options(RejectionReason::class)->required(),
            Textarea::make('note')->label('Note')->maxLength(500),
        ];
    }

    /**
     * Apply a decision to each selected lead the member may review; report
     * how many succeeded and why the others did not.
     *
     * @param  Collection<int, Lead>  $records
     * @param  Closure(Lead): mixed  $decide
     */
    private static function eachReviewed(Collection $records, string $verb, Closure $decide): void
    {
        $done = 0;
        $skipped = [];

        foreach ($records as $lead) {
            if (! self::canReview($lead)) {
                $skipped[] = "{$lead->reference}: not waiting for your review.";

                continue;
            }

            try {
                $decide($lead);
                $done++;
            } catch (ValidationException $exception) {
                $skipped[] = $lead->reference.': '.collect($exception->errors())->flatten()->first();
            }
        }

        Notification::make()
            ->title("{$done} ".str('lead')->plural($done)." {$verb}")
            ->body($skipped === [] ? null : implode("\n", array_slice($skipped, 0, 5)).(count($skipped) > 5 ? "\n…and ".(count($skipped) - 5).' more.' : ''))
            ->status($skipped === [] ? 'success' : 'warning')
            ->send();
    }

    /**
     * A select's state is the enum itself or its value, depending on how
     * the form was filled.
     *
     * @template TEnum of \BackedEnum
     *
     * @param  class-string<TEnum>  $enum
     * @return TEnum
     */
    private static function option(string $enum, mixed $state): \BackedEnum
    {
        return $state instanceof $enum ? $state : $enum::from($state);
    }

    private static function canReview(Lead $lead): bool
    {
        return $lead->review_status === ReviewStatus::Pending && Gate::allows('review', $lead);
    }

    private static function user(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
