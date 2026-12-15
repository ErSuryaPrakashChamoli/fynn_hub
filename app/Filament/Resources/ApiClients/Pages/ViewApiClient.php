<?php

namespace App\Filament\Resources\ApiClients\Pages;

use App\Filament\Resources\ApiClients\ApiClientResource;
use App\Filament\Resources\ApiClients\Concerns\ShowsIssuedCredentials;
use App\Models\ApiClient;
use App\Models\User;
use App\Services\Security\ApiClientIssuer;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * @property ApiClient $record
 */
class ViewApiClient extends ViewRecord
{
    use ShowsIssuedCredentials;

    protected static string $resource = ApiClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->visible(fn (): bool => $this->record->revoked_at === null),
            ActionGroup::make([
                Action::make('rotateSecret')
                    ->label('Rotate signing secret')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (): bool => $this->record->kind->signsRequests())
                    ->requiresConfirmation()
                    ->modalDescription('A new secret is created. The current one keeps working for '.ApiClientIssuer::RotationGraceDays.' days so the other system can switch without downtime.')
                    ->action(fn (ApiClientIssuer $issuer) => $this->showCredentials($issuer->rotateSecret($this->authorizedRecord(), $this->user()))),
                Action::make('rotateKey')
                    ->label(fn (): string => $this->record->kind->signsRequests() ? 'Rotate API key' : 'Rotate key')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('The current key stops working immediately. Update the other system straight away.')
                    ->action(fn (ApiClientIssuer $issuer) => $this->showCredentials($issuer->rotateKey($this->authorizedRecord(), $this->user()))),
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('The client can no longer call FynnHub. This cannot be undone; issue a new client instead.')
                    ->action(function (ApiClientIssuer $issuer): void {
                        $issuer->revoke($this->authorizedRecord(), $this->user());

                        Notification::make()->title('API client revoked')->success()->send();
                    }),
            ])
                ->label('Credentials')
                ->button()
                ->visible(fn (): bool => $this->record->revoked_at === null && Gate::allows('update', $this->record)),
        ];
    }

    private function authorizedRecord(): ApiClient
    {
        abort_unless($this->record->revoked_at === null && Gate::allows('update', $this->record), 403);

        return $this->record;
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}
