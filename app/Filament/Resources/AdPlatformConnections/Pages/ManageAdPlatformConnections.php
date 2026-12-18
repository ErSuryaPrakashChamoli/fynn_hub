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
            $this->connectAction('connectLinkedIn', AdPlatform::LinkedIn, 'Connect a LinkedIn member', 'Continue to LinkedIn', 'How your team will recognise this connection, such as the member\'s name.'),
            $this->connectAction('connectMicrosoft', AdPlatform::Microsoft, 'Connect a Microsoft Advertising user', 'Continue to Microsoft', 'How your team will recognise this connection, such as the user\'s name.'),
        ];
    }

    /**
     * Asks for the connection's name, then sends the member to the
     * platform's consent screen.
     */
    private function connectAction(string $name, AdPlatform $platform, string $label, string $submitLabel, string $helperText): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon(Heroicon::OutlinedPlus)
            ->authorize('create')
            ->schema([
                TextInput::make('name')
                    ->label('Name')
                    ->helperText($helperText)
                    ->required()
                    ->maxLength(100),
            ])
            ->modalSubmitActionLabel($submitLabel)
            ->action(function (array $data) use ($platform): void {
                $organization = Filament::getTenant();
                assert($organization instanceof Organization);

                $this->redirect(route('ad-platforms.connect', ['platform' => $platform->value, 'organization' => $organization->slug, 'name' => $data['name']]));
            });
    }
}
