<?php

namespace App\Filament\Resources\InboundMessages\Pages;

use App\Enums\InboundStatus;
use App\Filament\Resources\InboundMessages\InboundMessageResource;
use App\Models\InboundMessage;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListInboundMessages extends ListRecords
{
    protected static string $resource = InboundMessageResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),
            'attention' => Tab::make('Needs attention')
                ->badge(fn (): int => InboundMessage::query()->whereIn('status', [InboundStatus::Failed, InboundStatus::Held])->count())
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [InboundStatus::Failed, InboundStatus::Held])),
            'rejected' => Tab::make('Rejected')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', InboundStatus::Rejected)),
        ];
    }
}
