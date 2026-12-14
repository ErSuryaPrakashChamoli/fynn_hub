<?php

namespace App\Filament\Resources\OutboundDeliveries\Pages;

use App\Filament\Resources\OutboundDeliveries\OutboundDeliveryResource;
use App\Filament\Resources\OutboundDeliveries\Tables\OutboundDeliveriesTable;
use Filament\Resources\Pages\ViewRecord;

class ViewOutboundDelivery extends ViewRecord
{
    protected static string $resource = OutboundDeliveryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            OutboundDeliveriesTable::retryAction(),
            OutboundDeliveriesTable::cancelAction(),
        ];
    }
}
