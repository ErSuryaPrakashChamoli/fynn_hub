<?php

namespace App\Filament\Resources\ApiClients\Concerns;

use App\Enums\ApiClientKind;
use App\Services\Security\IssuedCredentials;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;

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
            'kind' => $credentials->client->kind->value,
        ]);
    }

    public function issuedCredentialsAction(): Action
    {
        return Action::make('issuedCredentials')
            ->modalHeading('Copy these credentials now')
            ->schema(fn (array $arguments): array => ($arguments['kind'] ?? null) === ApiClientKind::GoogleAds->value
                ? $this->googleAdsCredentials((string) ($arguments['key'] ?? ''))
                : array_values(array_filter([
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

    /**
     * What to paste into the lead form's webhook settings in Google Ads.
     *
     * @return list<Component>
     */
    private function googleAdsCredentials(string $key): array
    {
        return [
            Callout::make('The key will not be shown again.')
                ->description('In Google Ads, open the lead form, go to "Other data integration options" and paste both values, then press "Send test data". If the key is lost, rotate it and update every form that uses it.')
                ->warning(),
            TextEntry::make('webhookUrl')->label('Webhook URL')->state(route('webhooks.google-ads.receive'))->copyable()->fontFamily('mono'),
            TextEntry::make('key')->label('Key')->state($key)->copyable()->fontFamily('mono'),
        ];
    }
}
