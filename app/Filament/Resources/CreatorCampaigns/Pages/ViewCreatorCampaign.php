<?php

namespace App\Filament\Resources\CreatorCampaigns\Pages;

use App\Enums\CreatorBriefStatus;
use App\Enums\CreatorCampaignStatus;
use App\Filament\Resources\CreatorCampaigns\CreatorCampaignResource;
use App\Filament\Support\DomainRules;
use App\Models\CreatorCampaign;
use App\Models\User;
use App\Services\Creators\CreatorBriefs;
use App\Services\Creators\CreatorCampaignReport;
use App\Services\Creators\CreatorCampaigns;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * @property CreatorCampaign $record
 */
class ViewCreatorCampaign extends ViewRecord
{
    protected static string $resource = CreatorCampaignResource::class;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $summary = null;

    /**
     * The campaign's results, read once per request.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return $this->summary ??= app(CreatorCampaignReport::class)->summary($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('status')
                ->label('Change status')
                ->icon(Heroicon::OutlinedArrowPath)
                ->authorize('update')
                ->schema([
                    Select::make('status')
                        ->options(fn (): array => collect($this->record->status->nextStatuses())->mapWithKeys(fn (CreatorCampaignStatus $status): array => [$status->value => $status->getLabel()])->all())
                        ->required(),
                ])
                ->modalDescription('Completed and cancelled campaigns keep their creators and results, and can be reopened.')
                ->action(function (array $data): void {
                    $user = Filament::auth()->user();
                    assert($user instanceof User);
                    DomainRules::attempt(fn () => app(CreatorCampaigns::class)->changeCampaignStatus($this->record, CreatorCampaignStatus::from($data['status']), $user));
                    Notification::make()->title('The campaign is now '.$this->record->status->getLabel())->success()->send();
                    $this->redirect(CreatorCampaignResource::getUrl('view', ['record' => $this->record]));
                }),
            $this->briefAction(),
            $this->approveBriefAction(),
            EditAction::make(),
        ];
    }

    protected function briefAction(): Action
    {
        return Action::make('brief')
            ->label(fn (): string => $this->record->brief_status === null ? 'Write brief' : 'Edit brief')
            ->icon(Heroicon::OutlinedDocumentText)
            ->authorize('update')
            ->visible(fn (): bool => $this->record->status->isOpen())
            ->fillForm(fn (): array => ['brief' => $this->record->brief, 'brief_disclosure' => $this->record->brief_disclosure ?? '#ad'])
            ->schema([
                Textarea::make('brief')
                    ->label('Brief')
                    ->required()
                    ->rows(12)
                    ->maxLength(20000)
                    ->helperText('What to make and say, key messages, what to avoid, deadlines and links. Attach files under Brief files.'),
                TextInput::make('brief_disclosure')
                    ->label('Disclosure on every post')
                    ->required()
                    ->maxLength(200)
                    ->helperText('How creators show the post is paid, as advertising rules require: "#ad", "#collab" or the platform\'s paid partnership label.'),
            ])
            ->modalDescription('Saving a change makes a new version of the brief, which needs approval before it is sent.')
            ->modalWidth('3xl')
            ->action(function (array $data): void {
                DomainRules::attempt(fn () => app(CreatorBriefs::class)->save($this->record, $data['brief'], $data['brief_disclosure'], $this->user()));
                Notification::make()->title("Brief saved as version {$this->record->brief_version}")->success()->send();
            });
    }

    protected function approveBriefAction(): Action
    {
        return Action::make('approveBrief')
            ->label('Approve brief')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->authorize('update')
            ->visible(fn (): bool => $this->record->status->isOpen() && $this->record->brief_status === CreatorBriefStatus::Draft)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => "Approves version {$this->record->brief_version} as it stands, with its files, so it can be sent to the creators. Files still being checked for malware cannot be approved yet.")
            ->action(function (): void {
                DomainRules::attempt(fn () => app(CreatorBriefs::class)->approve($this->record, $this->user()), 'Not approved');
                Notification::make()->title("Version {$this->record->brief_version} of the brief approved")->success()->send();
            });
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
