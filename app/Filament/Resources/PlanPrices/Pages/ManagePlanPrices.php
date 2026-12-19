<?php

namespace App\Filament\Resources\PlanPrices\Pages;

use App\Filament\Resources\PlanPrices\PlanPriceResource;
use App\Services\Payments\SubscriptionPayments;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePlanPrices extends ManageRecords
{
    protected static string $resource = PlanPriceResource::class;

    public function getSubheading(): ?string
    {
        $missing = app(SubscriptionPayments::class)->missing();

        return $missing === []
            ? 'Owners can pay online for the plans listed here.'
            : 'Nobody can pay online yet. Missing: '.implode(', ', $missing).'.';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
