<?php

namespace App\Filament\Resources\WhatsAppNumbers\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\WhatsAppNumbers\WhatsAppNumberResource;
use App\Filament\Support\DomainRules;
use App\Models\WhatsAppNumber;
use App\Services\Marketing\WhatsApp\WhatsAppNumbers;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageWhatsAppNumbers extends ManageRecords
{
    protected static string $resource = WhatsAppNumberResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connect')
                ->label('Connect a number')
                ->icon(Heroicon::OutlinedPlus)
                ->authorize('create')
                ->modalDescription('From WhatsApp Manager (Meta Business Suite): the phone number ID and WhatsApp Business Account ID, and the access token of a system user with the whatsapp_business_messaging permission for the Meta app FLI uses. WhatsApp is asked about the number before it is saved.')
                ->schema([
                    Select::make('workspace_id')
                        ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                        ->options(fn (): array => ClientRequestResource::workspaceOptions())
                        ->required(),
                    TextInput::make('phone_number_id')->label('Phone number ID')->required()->maxLength(30),
                    TextInput::make('business_account_id')->label('WhatsApp Business Account ID')->required()->maxLength(30),
                    TextInput::make('access_token')->label('Access token')->password()->required()->maxLength(2000),
                ])
                ->action(function (array $data): void {
                    $number = DomainRules::attempt(fn (): WhatsAppNumber => app(WhatsAppNumbers::class)->connect(
                        (int) $data['workspace_id'],
                        (string) $data['phone_number_id'],
                        (string) $data['business_account_id'],
                        (string) $data['access_token'],
                        WhatsAppNumberResource::user(),
                    ));

                    Notification::make()->title('Connected '.$number->label())->body('Meta reports '.($number->connection_status ?? 'no status').', quality '.($number->quality_rating ?? 'unknown').'.')->success()->send();
                }),
        ];
    }
}
