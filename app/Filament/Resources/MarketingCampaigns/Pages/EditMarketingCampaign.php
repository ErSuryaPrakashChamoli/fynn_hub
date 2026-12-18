<?php

namespace App\Filament\Resources\MarketingCampaigns\Pages;

use App\Filament\Resources\MarketingCampaigns\MarketingCampaignResource;
use App\Filament\Support\DomainRules;
use App\Models\MarketingCampaign;
use App\Services\Marketing\CrossChannelCampaigns;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

/**
 * @property MarketingCampaign $record
 */
class EditMarketingCampaign extends EditRecord
{
    protected static string $resource = MarketingCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->modalDescription('Takes the campaign and its list of parts away. Spend, leads, messages and content stay as they are.')
                ->using(fn (MarketingCampaign $record): bool => DomainRules::attempt(fn (): bool => app(CrossChannelCampaigns::class)->delete($record), 'Not deleted')),
        ];
    }

    /**
     * The client and currency stay as created.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, ['name', 'objective', 'starts_on', 'ends_on', 'budget', 'outcome_value_fixed', 'outcome_value_percent']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
