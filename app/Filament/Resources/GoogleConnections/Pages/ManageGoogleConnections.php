<?php

namespace App\Filament\Resources\GoogleConnections\Pages;

use App\Filament\Resources\GoogleConnections\GoogleConnectionResource;
use App\Models\Organization;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageGoogleConnections extends ManageRecords
{
    protected static string $resource = GoogleConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connect')
                ->label('Connect a Google account')
                ->icon(Heroicon::OutlinedPlus)
                ->authorize('create')
                ->url(function (): string {
                    $organization = Filament::getTenant();
                    assert($organization instanceof Organization);

                    return route('google.connect', ['organization' => $organization->slug]);
                }),
        ];
    }
}
