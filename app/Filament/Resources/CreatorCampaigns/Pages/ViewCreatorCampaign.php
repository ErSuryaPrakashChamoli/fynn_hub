<?php

namespace App\Filament\Resources\CreatorCampaigns\Pages;

use App\Enums\CreatorCampaignStatus;
use App\Filament\Resources\CreatorCampaigns\CreatorCampaignResource;
use App\Filament\Support\DomainRules;
use App\Models\CreatorCampaign;
use App\Models\User;
use App\Services\Creators\CreatorCampaignReport;
use App\Services\Creators\CreatorCampaigns;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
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
            EditAction::make(),
        ];
    }
}
