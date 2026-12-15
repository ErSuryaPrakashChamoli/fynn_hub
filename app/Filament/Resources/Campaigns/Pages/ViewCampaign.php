<?php

namespace App\Filament\Resources\Campaigns\Pages;

use App\Enums\CampaignStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Filament\Resources\Campaigns\CampaignResource;
use App\Filament\Resources\Publications\PublicationResource;
use App\Filament\Support\DomainRules;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Marketing\AudienceResolver;
use App\Services\Marketing\CampaignManager;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * @property Campaign $record
 */
class ViewCampaign extends ViewRecord
{
    protected static string $resource = CampaignResource::class;

    public function getSubheading(): ?string
    {
        if ($this->record->status !== CampaignStatus::Draft) {
            return null;
        }

        $problems = app(CampaignManager::class)->problems($this->record);

        return $problems === [] ? null : 'Cannot be sent yet: '.implode(' ', $problems);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->sendNowAction(),
            $this->scheduleAction(),
            $this->cancelAction(),
            $this->sendTestAction(),
            EditAction::make(),
            DeleteAction::make(),
        ];
    }

    protected function sendNowAction(): Action
    {
        return Action::make('sendNow')
            ->label('Send now')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->authorize('send')
            ->visible(fn (): bool => $this->record->status === CampaignStatus::Draft)
            ->requiresConfirmation()
            ->modalHeading(fn (): string => "Send \"{$this->record->name}\" now?")
            ->modalDescription(fn (): string => $this->audienceNote())
            ->modalSubmitActionLabel('Send')
            ->action(function (): void {
                DomainRules::attempt(fn () => app(CampaignManager::class)->schedule($this->record, null, $this->user()));
                Notification::make()->title('Sending started')->success()->send();
                $this->refreshFormData(['status', 'scheduled_for']);
            });
    }

    protected function scheduleAction(): Action
    {
        return Action::make('schedule')
            ->icon(Heroicon::OutlinedCalendar)
            ->color('gray')
            ->authorize('send')
            ->visible(fn (): bool => $this->record->status === CampaignStatus::Draft)
            ->modalDescription(fn (): string => $this->audienceNote())
            ->schema([
                DateTimePicker::make('scheduled_for')
                    ->label('Send at')
                    ->timezone(PublicationResource::timezone())
                    ->helperText('Times are in '.PublicationResource::timezone().'.')
                    ->seconds(false)
                    ->minDate(now()->startOfMinute())
                    ->maxDate(now()->addYear())
                    ->required(),
            ])
            ->action(function (array $data): void {
                DomainRules::attempt(fn () => app(CampaignManager::class)->schedule($this->record, CarbonImmutable::parse((string) $data['scheduled_for'], 'UTC'), $this->user()));
                Notification::make()->title('Campaign scheduled')->success()->send();
                $this->refreshFormData(['status', 'scheduled_for']);
            });
    }

    protected function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Cancel campaign')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->authorize('send')
            ->visible(fn (): bool => in_array($this->record->status, [CampaignStatus::Scheduled, CampaignStatus::Sending], true))
            ->requiresConfirmation()
            ->modalDescription('Messages not sent yet are skipped. Messages already sent cannot be recalled.')
            ->action(function (): void {
                DomainRules::attempt(fn () => app(CampaignManager::class)->cancel($this->record, $this->user()));
                Notification::make()->title('Campaign cancelled')->success()->send();
                $this->refreshFormData(['status', 'finished_at', 'skipped']);
            });
    }

    protected function sendTestAction(): Action
    {
        return Action::make('sendTest')
            ->label('Send test to me')
            ->icon(Heroicon::OutlinedBeaker)
            ->color('gray')
            ->authorize('send')
            ->visible(fn (): bool => $this->record->channel === MessageChannel::Email && $this->record->template !== null)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => 'Sends the email, with sample values, to '.$this->user()->email.'.')
            ->action(function (): void {
                DomainRules::attempt(fn () => app(CampaignManager::class)->sendTest($this->record->template, $this->user()));
                Notification::make()->title('Test email sent')->success()->send();
            });
    }

    private function audienceNote(): string
    {
        $people = $this->record->segment === null ? 0 : app(AudienceResolver::class)->count($this->record->segment);

        return 'The audience has '.number_format($people).' '.($people === 1 ? 'person' : 'people').' now. Each is checked before sending: '
            .($this->record->purpose === MessagePurpose::Marketing ? 'only people who agreed to marketing, have not unsubscribed and are under the weekly limit get it.' : 'people who refused contact are skipped.');
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
