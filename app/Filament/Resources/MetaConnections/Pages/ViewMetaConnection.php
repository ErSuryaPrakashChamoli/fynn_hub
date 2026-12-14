<?php

namespace App\Filament\Resources\MetaConnections\Pages;

use App\Filament\Resources\MetaConnections\MetaConnectionResource;
use App\Models\MetaConnection;
use App\Services\Meta\MetaConnectionManager;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * @property MetaConnection $record
 */
class ViewMetaConnection extends ViewRecord
{
    protected static string $resource = MetaConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkToken')
                ->label('Check token')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('update', $this->record))
                ->action(fn (MetaConnectionManager $meta) => MetaConnectionResource::attempt(function () use ($meta): string {
                    abort_unless(Gate::allows('update', $this->record), 403);

                    return 'Token status: '.$meta->checkToken($this->record)->getLabel();
                })),
            Action::make('discoverPages')
                ->label('Discover Pages')
                ->icon(Heroicon::OutlinedMagnifyingGlass)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('update', $this->record))
                ->action(fn (MetaConnectionManager $meta) => MetaConnectionResource::attempt(function () use ($meta): string {
                    abort_unless(Gate::allows('update', $this->record), 403);

                    return $meta->discoverPages($this->record).' Pages found. Subscribe each Page to receive its leads.';
                })),
            EditAction::make(),
        ];
    }
}
