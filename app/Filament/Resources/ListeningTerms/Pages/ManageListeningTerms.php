<?php

namespace App\Filament\Resources\ListeningTerms\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ListeningTerms\ListeningTermResource;
use App\Filament\Support\DomainRules;
use App\Services\Reputation\Listening;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageListeningTerms extends ManageRecords
{
    protected static string $resource = ListeningTermResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('track')
                ->label('Track a term')
                ->icon(Heroicon::OutlinedPlus)
                ->authorize('create')
                ->modalDescription('A hashtag (#acmeloans), a handle (@acmeloans) or words (Acme Home Loans). Reviews and mentions already recorded for the client that contain it are matched at once.')
                ->schema([
                    Select::make('workspace_id')
                        ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                        ->options(fn (): array => ClientRequestResource::workspaceOptions())
                        ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                        ->required(),
                    TextInput::make('term')->required()->maxLength(100),
                    TextInput::make('competitor')
                        ->label('Competitor')
                        ->maxLength(150)
                        ->helperText('Name the competitor when the term is theirs. Mentions naming only competitors\' terms need no response.'),
                ])
                ->action(function (array $data): void {
                    $result = DomainRules::attempt(fn (): array => app(Listening::class)->track((int) $data['workspace_id'], (string) $data['term'], $data['competitor'] ?? null, ListeningTermResource::user()));

                    Notification::make()->title("Tracking {$result['term']->term}")->body(ListeningTermResource::foundIn($result['matched']))->success()->send();
                }),
        ];
    }
}
