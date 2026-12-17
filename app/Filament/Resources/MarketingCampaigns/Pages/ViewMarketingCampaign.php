<?php

namespace App\Filament\Resources\MarketingCampaigns\Pages;

use App\Filament\Resources\MarketingCampaigns\MarketingCampaignResource;
use App\Models\MarketingCampaign;
use App\Services\Marketing\CrossChannelReport;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Collection;

/**
 * @property MarketingCampaign $record
 */
class ViewMarketingCampaign extends ViewRecord
{
    protected static string $resource = MarketingCampaignResource::class;

    private ?CrossChannelReport $report = null;

    /**
     * The campaign's results, read once per request.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return $this->report()->summary($this->record);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function ads(): Collection
    {
        return $this->report()->ads($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }

    private function report(): CrossChannelReport
    {
        return $this->report ??= app(CrossChannelReport::class);
    }
}
