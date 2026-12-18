<?php

namespace App\Filament\Resources\ReputationItems\Pages;

use App\Enums\Permission;
use App\Enums\ReplyTarget;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Filament\Resources\ReputationItems\ReputationItemResource;
use App\Filament\Support\DomainRules;
use App\Models\ReputationItem;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Google\GoogleBusinessReviews;
use App\Services\Meta\MetaComments;
use App\Services\Reputation\Reputation;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * The review or mention and its response: draft, approval, posting, or
 * closing it as needing none.
 *
 * @property ReputationItem $record
 */
class ViewReputationItem extends ViewRecord
{
    protected static string $resource = ReputationItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('draft')
                ->label(fn (): string => $this->record->reply_draft === null ? 'Draft reply' : 'Edit reply')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn (): bool => $this->record->status->isOpen() && $this->canManage())
                ->fillForm(fn (): array => ['reply_draft' => $this->record->reply_draft])
                ->schema([Textarea::make('reply_draft')->label('Reply')->rows(6)->required()->maxLength(5000)])
                ->modalDescription('A reply drafted or changed here needs approving before it is posted.')
                ->action(fn (array $data) => $this->run(fn (Reputation $reputation, User $user) => $reputation->draftReply($this->record, $data['reply_draft'], $user), 'Reply drafted')),
            Action::make('suggest')
                ->label('Suggest a reply')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('gray')
                ->visible(fn (): bool => $this->record->status->isOpen() && $this->canManage() && $this->aiIsAvailable())
                ->schema([
                    Textarea::make('guidance')
                        ->label('What should the reply say?')
                        ->placeholder('Optional: an apology for the wait, our helpline 1800 123 4567')
                        ->rows(3)
                        ->maxLength(500),
                ])
                ->modalDescription(fn (): string => ($this->record->reply_draft !== null ? 'The suggestion replaces the current draft. ' : '')
                    .'The AI is sent the review, its rating, the platform and the client\'s name, with anything you add here. Read and edit the suggestion before it is approved.')
                ->modalSubmitActionLabel('Suggest')
                ->action(fn (array $data) => $this->run(fn (Reputation $reputation, User $user) => $reputation->suggestReply($this->record, $user, $data['guidance'] ?? null), 'Reply suggested: read and edit it before approval')),
            Action::make('approve')
                ->label('Approve reply')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (): bool => $this->record->status === ReputationStatus::Drafted && $this->user()->hasPermission(Permission::ApproveContent))
                ->requiresConfirmation()
                ->modalDescription(fn (): string => ($this->record->reply_draft_by_ai ? "Suggested by AI and not edited since. Check it before approving.\n\n" : '').$this->record->reply_draft)
                ->action(fn () => $this->run(fn (Reputation $reputation, User $user) => $reputation->approveReply($this->record, $user), 'Reply approved')),
            Action::make('postToGoogle')
                ->label('Post reply on Google')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('success')
                ->visible(fn (): bool => $this->record->status === ReputationStatus::Approved && $this->canManage() && $this->record->source->importsGoogleReviews() && filled($this->record->external_id))
                ->requiresConfirmation()
                ->modalDescription(fn (): string => "The approved reply is posted on Google as {$this->record->source->googleConnection?->label()}. Google may check it before showing it.\n\n".$this->record->reply_draft)
                ->modalSubmitActionLabel('Post')
                ->action(fn () => $this->run(fn (Reputation $reputation, User $user) => app(GoogleBusinessReviews::class)->reply($this->record, $user), 'Reply posted on Google')),
            Action::make('postToMeta')
                ->label(fn (): string => 'Post reply on '.($this->record->reply_target?->platformName() ?? 'Meta'))
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('success')
                ->visible(fn (): bool => $this->record->status === ReputationStatus::Approved && $this->canManage() && $this->record->reply_target !== null && $this->record->source->importsMetaComments())
                ->requiresConfirmation()
                ->modalDescription(fn (): string => 'The approved reply is posted under the comment as '.($this->record->reply_target === ReplyTarget::InstagramComment && filled($this->record->source->metaPage?->instagram_username) ? '@'.$this->record->source->metaPage->instagram_username : $this->record->source->metaPage?->name).". It appears at once.\n\n".$this->record->reply_draft)
                ->modalSubmitActionLabel('Post')
                ->action(fn () => $this->run(fn (Reputation $reputation, User $user) => app(MetaComments::class)->reply($this->record, $user), 'Reply posted on '.$this->record->reply_target?->platformName())),
            Action::make('responded')
                ->label('Record as posted')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->visible(fn (): bool => $this->record->status === ReputationStatus::Approved && $this->canManage())
                ->fillForm(fn (): array => ['reply' => $this->record->reply_draft, 'responded_at' => now()])
                ->schema([
                    Textarea::make('reply')->label('Reply as posted')->rows(6)->required()->maxLength(5000),
                    DateTimePicker::make('responded_at')->label('Posted')->seconds(false)->timezone(fn (): string => TenantContext::timezone())->required(),
                ])
                ->modalDescription('Post the approved reply on the platform, then record it here as it was posted.')
                ->action(fn (array $data) => $this->run(fn (Reputation $reputation, User $user) => $reputation->markResponded(
                    $this->record,
                    $data['reply'],
                    CarbonImmutable::parse((string) $data['responded_at'], (string) config('app.timezone'))->toIso8601String(),
                    $user,
                ), 'Reply recorded')),
            ActionGroup::make([
                Action::make('assign')
                    ->label('Assign')
                    ->icon(Heroicon::OutlinedUser)
                    ->visible(fn (): bool => $this->record->status->isOpen() && $this->canManage())
                    ->fillForm(fn (): array => ['assigned_user_id' => $this->record->assigned_user_id])
                    ->schema([
                        Select::make('assigned_user_id')
                            ->label('Handled by')
                            ->options(fn (): array => Reputation::assignableMembers($this->record->workspace_id)->mapWithKeys(fn (User $member): array => [$member->getKey() => $member->name])->all())
                            ->placeholder('No one'),
                    ])
                    ->action(fn (array $data) => $this->run(fn (Reputation $reputation, User $user) => $reputation->assign(
                        $this->record,
                        filled($data['assigned_user_id'] ?? null) ? User::query()->findOrFail($data['assigned_user_id']) : null,
                        $user,
                    ), 'Saved')),
                Action::make('sentiment')
                    ->label('Correct sentiment')
                    ->icon(Heroicon::OutlinedFaceSmile)
                    ->visible(fn (): bool => $this->canManage())
                    ->fillForm(fn (): array => ['sentiment' => $this->record->sentiment->value])
                    ->schema([Select::make('sentiment')->options(Sentiment::class)->required()])
                    ->action(fn (array $data) => $this->run(fn (Reputation $reputation, User $user) => $reputation->setSentiment($this->record, Sentiment::from($data['sentiment']), $user), 'Sentiment saved')),
                Action::make('close')
                    ->label('No response needed')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->visible(fn (): bool => $this->record->status->isOpen() && $this->canManage())
                    ->schema([Textarea::make('closed_reason')->label('Why')->required()->maxLength(500)])
                    ->action(fn (array $data) => $this->run(fn (Reputation $reputation, User $user) => $reputation->close($this->record, $data['closed_reason'], $user), 'Closed')),
                Action::make('reopen')
                    ->label('Reopen')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->visible(fn (): bool => $this->record->status === ReputationStatus::NotNeeded && $this->canManage())
                    ->requiresConfirmation()
                    ->action(fn () => $this->run(fn (Reputation $reputation, User $user) => $reputation->reopen($this->record, $user), 'Reopened')),
            ]),
        ];
    }

    /**
     * Run a step of the workflow, report it, and show the item again.
     *
     * @param  callable(Reputation, User): mixed  $step
     */
    private function run(callable $step, string $done): void
    {
        DomainRules::attempt(fn () => $step(app(Reputation::class), $this->user()));
        Notification::make()->title($done)->success()->send();
        $this->redirect(ReputationItemResource::getUrl('view', ['record' => $this->record]));
    }

    private function aiIsAvailable(): bool
    {
        $organization = TenantContext::organization();

        return $organization !== null && app(AiAssistant::class)->isAvailableTo($organization);
    }

    private function canManage(): bool
    {
        return Gate::allows('update', $this->record);
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
