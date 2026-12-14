<?php

namespace App\Filament\Resources\ApiClients\Concerns;

use App\Services\Security\IssuedCredentials;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;

/**
 * Shows a newly issued API key or signing secret once, in a modal, right
 * after it is created. FynnHub stores only a hash of the key and an
 * encrypted secret, so neither can be displayed again later.
 */
trait ShowsIssuedCredentials
{
    protected function showCredentials(IssuedCredentials $credentials): void
    {
        $this->replaceMountedAction('issuedCredentials', [
            'key' => $credentials->plainKey,
            'secret' => $credentials->plainSecret,
        ]);
    }

    public function issuedCredentialsAction(): Action
    {
        return Action::make('issuedCredentials')
            ->modalHeading('Copy these credentials now')
            ->schema(fn (array $arguments): array => array_values(array_filter([
                Callout::make('They will not be shown again.')
                    ->description('Store them in the other system\'s environment settings or a password manager. If they are lost, rotate them.')
                    ->warning(),
                filled($arguments['key'] ?? null)
                    ? TextEntry::make('key')->label('API key (Authorization: Bearer …)')->state($arguments['key'])->copyable()->fontFamily('mono')
                    : null,
                filled($arguments['secret'] ?? null)
                    ? TextEntry::make('secret')->label('Signing secret (HMAC-SHA256)')->state($arguments['secret'])->copyable()->fontFamily('mono')
                    : null,
            ])))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('I have stored them')
            ->closeModalByClickingAway(false);
    }
}
