<?php

namespace App\Filament\Resources\Alerts\Pages;

use App\Enums\AlertStatus;
use App\Filament\Resources\Alerts\AlertResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListAlerts extends ListRecords
{
    protected static string $resource = AlertResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'active' => Tab::make('Active')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', [AlertStatus::Open, AlertStatus::Acknowledged])),
            'resolved' => Tab::make('Resolved')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', AlertStatus::Resolved)),
            'all' => Tab::make('All'),
        ];
    }
}
