<?php

namespace App\Filament\Resources\OutboundDeliveries\Pages;

use App\Enums\DeliveryStatus;
use App\Filament\Resources\OutboundDeliveries\OutboundDeliveryResource;
use App\Models\OutboundDelivery;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOutboundDeliveries extends ListRecords
{
    protected static string $resource = OutboundDeliveryResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),
            'open' => Tab::make('Waiting')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [DeliveryStatus::Pending, DeliveryStatus::Sending, DeliveryStatus::Retrying])),
            'failed' => Tab::make('Failed or rejected')
                ->badge(fn (): int => OutboundDelivery::query()->whereIn('status', [DeliveryStatus::Failed, DeliveryStatus::Rejected])->count())
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [DeliveryStatus::Failed, DeliveryStatus::Rejected])),
            'done' => Tab::make('Delivered')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [DeliveryStatus::Delivered, DeliveryStatus::Duplicate])),
        ];
    }
}
