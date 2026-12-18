<?php

namespace App\Filament\Resources\ErrorGroups\Pages;

use App\Enums\ErrorStatus;
use App\Filament\Resources\ErrorGroups\ErrorGroupResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListErrorGroups extends ListRecords
{
    protected static string $resource = ErrorGroupResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            ...collect(ErrorStatus::cases())->mapWithKeys(fn (ErrorStatus $status): array => [
                $status->value => Tab::make($status->getLabel())->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', $status)),
            ])->all(),
            'all' => Tab::make('All'),
        ];
    }
}
