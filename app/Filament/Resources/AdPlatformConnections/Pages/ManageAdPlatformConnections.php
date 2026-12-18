<?php

namespace App\Filament\Resources\AdPlatformConnections\Pages;

use App\Enums\AdPlatform;
use App\Filament\Resources\AdPlatformConnections\AdPlatformConnectionResource;
use App\Models\Organization;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageAdPlatformConnections extends ManageRecords
{
    protected static string $resource = AdPlatformConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connectLinkedIn')
                ->label('Connect a LinkedIn member')
                ->icon(Heroicon::OutlinedPlus)
                ->authorize('create')
                ->schema([
                    TextInput::make('name')
                        ->label('Name')
                        ->helperText('How your team will recognise this connection, such as the member\'s name.')
                        ->required()
                        ->maxLength(100),
                ])
                ->modalSubmitActionLabel('Continue to LinkedIn')
                ->action(function (array $data): void {
                    $organization = Filament::getTenant();
                    assert($organization instanceof Organization);

                    $this->redirect(route('ad-platforms.connect', ['platform' => AdPlatform::LinkedIn->value, 'organization' => $organization->slug, 'name' => $data['name']]));
                }),
        ];
    }
}
